#!/bin/bash
set -e

# Some platforms create bind-mounted directories as root when they do not exist yet,
# so ownership is fixed on every start before Apache runs.
chown -R www-data:www-data \
    /var/www/html/var \
    /var/www/html/public/fileadmin \
    /var/www/html/public/typo3temp 2>/dev/null || true

# Stale serialized TCA can break the bootstrap outright ("Typed property must not
# be accessed before initialization") after an extension adds readonly properties.
# This has to happen before anything else, which needs a working bootstrap itself.
rm -rf /var/www/html/var/cache/* 2>/dev/null || true

cd /var/www/html

# Has the database been initialised at all? extension:setup assumes an existing
# schema and fails deep inside the bootstrap when the cache tables are missing,
# reporting a confusing TcaSchemaFactory error rather than "no tables".
DB_READY=$(php -r '
$host = getenv("TYPO3_DATABASE_HOST") ?: "";
$user = getenv("TYPO3_DATABASE_USERNAME") ?: "";
$pass = getenv("TYPO3_DATABASE_PASSWORD") ?: "";
$name = getenv("TYPO3_DATABASE_NAME") ?: "";
if ($host === "" || $name === "") { echo "unknown"; exit; }
$conn = @mysqli_connect($host, $user, $pass, $name);
if (!$conn) { echo "unreachable"; exit; }
$res = @mysqli_query($conn, "SHOW TABLES LIKE \"be_users\"");
echo ($res && mysqli_num_rows($res) > 0) ? "ready" : "empty";
' 2>/dev/null || echo unknown)

if [ "$DB_READY" = "empty" ]; then
    echo "[docker-entrypoint] Empty database detected - running initial setup"
    # setup --force replaces settings.php with a generic one, dropping the
    # extension configuration this hub is built around. It is put back below.
    cp -p config/system/settings.php /tmp/settings.php
    # Passwords go in through the environment, not the command line: quotes and
    # dollar signs in them would not survive the shell.
    TYPO3_DB_PASSWORD="${TYPO3_DATABASE_PASSWORD}" \
    TYPO3_SETUP_ADMIN_PASSWORD="${TYPO3_ADMIN_PASSWORD}" \
    su -s /bin/bash www-data -c "php vendor/bin/typo3 setup \
        --driver=mysqli \
        --host=\"${TYPO3_DATABASE_HOST}\" \
        --port=\"${TYPO3_DATABASE_PORT:-3306}\" \
        --dbname=\"${TYPO3_DATABASE_NAME}\" \
        --username=\"${TYPO3_DATABASE_USERNAME}\" \
        --admin-username=\"${TYPO3_ADMIN_USERNAME:-admin}\" \
        --admin-email=\"${TYPO3_ADMIN_EMAIL:-admin@example.com}\" \
        --project-name=\"TypoVigil\" \
        --server-type=other \
        --no-interaction --force 2>&1" || \
        echo "[docker-entrypoint] WARNING: initial setup failed - check output above"
    mv /tmp/settings.php config/system/settings.php
fi

su -s /bin/bash www-data -c \
    "php vendor/bin/typo3 cache:flush 2>/dev/null || true"

# Language packs live under var/cache, which the rm -rf above just wiped —
# without this, every backend user on a non-English UI language sees
# "[ Missing label ]" after each deploy until someone reinstalls the
# language manually in the backend. Idempotent and quick when already
# current, so running it on every start is fine.
su -s /bin/bash www-data -c \
    "php vendor/bin/typo3 language:update de 2>&1" || \
    echo "[docker-entrypoint] WARNING: language:update failed - check output above"

# Adds missing tables and columns from extensions. Safe on every start: it only
# adds, never drops. stderr is kept so failures show up in the container logs.
su -s /bin/bash www-data -c \
    "php vendor/bin/typo3 extension:setup 2>&1" || \
    echo "[docker-entrypoint] WARNING: extension:setup exited non-zero - check output above"

# Pages, login and folders for a new hub. Does nothing once any page exists.
su -s /bin/bash www-data -c "php vendor/bin/typo3 typovigil:setup 2>&1" || \
    echo "[docker-entrypoint] WARNING: typovigil:setup failed - check output above"

# Upgrade wizards (e.g. migrations of third-party extensions) never run on a deploy
# otherwise. Wizards that are already done are skipped, so this is safe on every start.
su -s /bin/bash www-data -c "php vendor/bin/typo3 upgrade:run --no-interaction 2>&1" || \
    echo "[docker-entrypoint] WARNING: upgrade:run exited non-zero - check output above"

# Hourly upstream check. Without this nothing ever queries Packagist and
# get.typo3.org: the agents keep reporting their versions, but no comparison
# happens and every data source stays "not queried yet" in the footer.
#
# A cron in the container rather than a scheduler task: it needs no record in
# the database and therefore survives a redeploy onto a fresh volume.
# A cron job inherits none of the container's environment, and the database
# credentials arrive exactly that way. Without this the check runs on schedule
# but cannot connect, failing silently every hour. Written 0600 and owned by
# www-data: it holds the database password.
# TYPOVIGIL_* is included for the same reason: EdenAiClient reads its API
# credentials from ENV first (config/system has no persistent volume, so
# values entered only in the extension configuration module are lost on
# every deploy — see EdenAiClient's class comment).
# printf %q rather than wrapping in quotes by hand: a password containing a
# quote, $ or backslash would otherwise produce a broken file, and the job
# would fail silently every hour — the very bug this fixes.
: > /var/www/html/var/cron-env.sh
while IFS='=' read -r -d '' key value; do
    case "$key" in
        TYPO3_*|TYPOVIGIL_*) printf 'export %s=%q\n' "$key" "$value" >> /var/www/html/var/cron-env.sh ;;
    esac
done < <(env -0)
chmod 0600 /var/www/html/var/cron-env.sh
chown www-data:www-data /var/www/html/var/cron-env.sh

printf '%s\n' \
    'SHELL=/bin/bash' \
    'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin' \
    '17 * * * * www-data . /var/www/html/var/cron-env.sh && cd /var/www/html && php vendor/bin/typo3 typovigil:check-and-analyze >> /var/log/typovigil-check.log 2>&1' \
    '' \
    > /etc/cron.d/typovigil
chmod 0644 /etc/cron.d/typovigil
touch /var/log/typovigil-check.log
chown www-data:www-data /var/log/typovigil-check.log
cron

# Backup worker: consumes the "backup" transport so the backend's "Back up
# now" button no longer blocks on the dump — see BackendController and
# Classes/Queue. Same pattern as cron above: a plain background loop, no
# supervisor. messenger:consume exits on its own after --time-limit (a
# safety net against memory leaks in a long-running PHP process), so the
# loop just restarts it; `|| true` keeps a single failed run from killing
# the loop.
touch /var/log/typovigil-backup-worker.log
chown www-data:www-data /var/log/typovigil-backup-worker.log
su -s /bin/bash www-data -c '
    cd /var/www/html
    while true; do
        php vendor/bin/typo3 messenger:consume backup --time-limit=55 >> /var/log/typovigil-backup-worker.log 2>&1 || true
    done
' &

exec docker-php-entrypoint "$@"
