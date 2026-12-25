#!/bin/sh
# Sets up a complete TypoVigil hub with Docker.
#
#   ./install.sh                                     trial on http://localhost:8080
#   ./install.sh https://hub.example.org             own server, certificate included
#   ./install.sh https://hub.example.org --no-https  behind an existing proxy
#
# Running it again updates the hub and keeps .env, and with it all passwords.
set -eu
cd "$(dirname "$0")"

url="${1:-}"
case "$url" in
    ''|https://*|http://localhost|http://localhost:*) ;;
    *) echo "The address must start with https:// (agents refuse to send their token otherwise)." >&2; exit 1 ;;
esac

docker compose version >/dev/null 2>&1 || { echo "Docker with the compose plugin is required: https://docs.docker.com/engine/install/" >&2; exit 1; }

random() { od -An -tx1 -N "$1" /dev/urandom | tr -d ' \n'; }

if [ ! -f .env ]; then
    url="${url:-http://localhost:8080}"
    port="${url#http://localhost}"
    case "$port" in
        :*) port="${port#:}" ;;
        '') port=80 ;;
        *) port=8080 ;;
    esac
    profiles=
    case "$url" in https://*) [ "${2:-}" = "--no-https" ] || profiles=https ;; esac

    umask 077
    # The prefix covers the character classes TYPO3 demands of a password.
    cat > .env <<EOF
BASE_URL=${url%/}
HUB_PORT=${port%/}
COMPOSE_PROFILES=$profiles
DB_PASSWORD=$(random 24)
ENCRYPTION_KEY=$(random 48)
ADMIN_PASSWORD=Tv1!$(random 12)
EOF
elif [ -n "$url" ] && ! grep -qxF "BASE_URL=${url%/}" .env; then
    echo "This hub is already set up under another address. Change BASE_URL in .env and run ./install.sh without arguments." >&2
    exit 1
fi

docker compose up -d --build --wait --wait-timeout 300

value() { sed -n "s/^$1=//p" .env; }
echo
echo "TypoVigil is running."
echo "  Backend:  $(value BASE_URL)/typo3/"
echo "  User:     admin"
echo "  Password: $(value ADMIN_PASSWORD)   (set on the first start, also in .env)"
echo
echo "Next: Sites > TypoVigil > New project. It shows the command that connects a site."
