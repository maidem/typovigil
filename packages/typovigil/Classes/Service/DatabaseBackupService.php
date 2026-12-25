<?php

declare(strict_types=1);

namespace Maidemde\Typovigil\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * Dumps a monitored project's database.
 *
 * TypoVigil does this itself rather than asking the hosting platform,
 * because the platform's API can only schedule database backups, not run
 * one now — and "press the button, get a backup" is the whole point. The
 * storage side is different: there the platform does offer an immediate
 * trigger, so BackupBeforeUpdateService still uses it.
 *
 * Credentials come from the project record, the password encrypted via
 * SecretCipher.
 */
final readonly class DatabaseBackupService
{
    /** Big databases take a while; the default 60s would cut them off. */
    private const TIMEOUT = 600;

    private const DEFAULT_DIRECTORY = 'var/backups';

    public function __construct(
        private SecretCipher $cipher,
        private ExtensionConfiguration $extensionConfiguration,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<string, mixed> $project
     */
    public static function isConfigured(array $project): bool
    {
        return trim((string)($project['db_host'] ?? '')) !== ''
            && trim((string)($project['db_name'] ?? '')) !== ''
            && trim((string)($project['db_user'] ?? '')) !== '';
    }

    /**
     * @param array<string, mixed> $project
     * @return array{success: bool, file: string, message: string}
     */
    public function run(array $project): array
    {
        if (!self::isConfigured($project)) {
            return ['success' => false, 'file' => '', 'message' => 'No database credentials on this project.'];
        }

        $password = $this->cipher->decrypt((string)($project['db_password'] ?? ''));
        if ($password === '') {
            return ['success' => false, 'file' => '', 'message' => 'The stored database password could not be read.'];
        }

        $directory = $this->directory();
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            return ['success' => false, 'file' => '', 'message' => 'Backup directory is not writable: ' . $directory];
        }

        $file = sprintf(
            '%s/project-%d-%s.sql.gz',
            rtrim($directory, '/'),
            (int)($project['uid'] ?? 0),
            date('Ymd-His')
        );

        // A restore dumps the current state first: never over an existing file,
        // which could be the very one about to be restored.
        for ($i = 2; is_file($file); $i++) {
            $file = preg_replace('/(-\d+)?\.sql\.gz$/', '', $file) . '-' . $i . '.sql.gz';
        }

        // mariadb-dump piped through gzip, both as arguments rather than a
        // shell string: a password or database name containing a quote would
        // otherwise break the command, and worse, could inject into it.
        // MYSQL_PWD instead of --password: the latter is visible in the
        // process list to every user on the machine.
        $dump = new Process(
            [
                $this->binary('mariadb-dump', 'mysqldump'),
                '--host=' . trim((string)$project['db_host']),
                '--port=' . (int)($project['db_port'] ?: 3306),
                '--user=' . trim((string)$project['db_user']),
                '--single-transaction',
                '--quick',
                // Without this a dump of a database with routines or events
                // silently omits them.
                '--routines',
                '--events',
                trim((string)$project['db_name']),
            ],
            null,
            ['MYSQL_PWD' => $password],
            null,
            self::TIMEOUT
        );

        $gzip = new Process(['gzip', '-c'], null, null, null, self::TIMEOUT);

        try {
            $handle = fopen($file, 'wb');
            if ($handle === false) {
                return ['success' => false, 'file' => '', 'message' => 'Cannot write ' . $file];
            }

            $gzip->setInput($dump->getIterator(Process::ITER_SKIP_ERR));
            $dump->start();
            $gzip->run(static function (string $type, string $buffer) use ($handle): void {
                if ($type === Process::OUT) {
                    fwrite($handle, $buffer);
                }
            });
            fclose($handle);

            if (!$dump->isSuccessful()) {
                @unlink($file);
                $this->logger->warning('TypoVigil: database dump failed', [
                    'project' => $project['uid'] ?? 0,
                    // The dump's stderr names the real cause (access denied,
                    // unknown database, host unreachable) and contains no
                    // password — MYSQL_PWD keeps it out of both argv and here.
                    'stderr' => substr($dump->getErrorOutput(), 0, 500),
                ]);

                return ['success' => false, 'file' => '', 'message' => 'The database dump failed — see the log.'];
            }

            // An empty or near-empty file means the dump produced nothing
            // useful; reporting success on that would be the worst outcome
            // of all, because the update would then be unlocked.
            if (!is_file($file) || filesize($file) < 100) {
                @unlink($file);

                return ['success' => false, 'file' => '', 'message' => 'The dump came out empty.'];
            }

            return [
                'success' => true,
                'file' => $file,
                'message' => sprintf('Database backed up (%s).', self::humanSize((int)filesize($file))),
            ];
        } catch (ProcessTimedOutException) {
            @unlink($file);

            return ['success' => false, 'file' => '', 'message' => 'The database dump timed out.'];
        } catch (\Throwable $e) {
            @unlink($file);
            $this->logger->warning('TypoVigil: database dump failed', [
                'project' => $project['uid'] ?? 0,
                'exception' => $e->getMessage(),
            ]);

            return ['success' => false, 'file' => '', 'message' => 'The database dump failed — see the log.'];
        }
    }

    /**
     * Dumps of one project, newest first.
     *
     * @return list<string> full paths
     */
    public function listBackups(int $projectUid): array
    {
        $files = glob(sprintf('%s/project-%d-*.sql.gz', rtrim($this->directory(), '/'), $projectUid)) ?: [];
        rsort($files);

        return $files;
    }

    /**
     * Loads a dump back into the project's database, overwriting it.
     *
     * The current state is dumped first, so a restore of the wrong file can be
     * undone the same way. Tables created after the dump was taken stay.
     *
     * @param array<string, mixed> $project
     * @param string $name file name as listed by listBackups()
     * @return array{success: bool, safetyFile: string, message: string}
     */
    public function restore(array $project, string $name): array
    {
        $fail = static fn(string $message, string $safety = ''): array
            => ['success' => false, 'safetyFile' => $safety, 'message' => $message];

        // Only a name from the list: no paths, no other project's dump.
        $file = '';
        foreach ($this->listBackups((int)($project['uid'] ?? 0)) as $candidate) {
            if (basename($candidate) === $name) {
                $file = $candidate;
            }
        }
        if ($file === '') {
            return $fail('No such backup for this project: ' . $name);
        }
        // Before anything is touched: a cut-off file would leave half a database.
        if (!self::isCompleteDump($file)) {
            return $fail('This file is not a complete dump, nothing was changed.');
        }

        $safety = $this->run($project);
        if (!$safety['success']) {
            return $fail('Could not save the current state first, nothing was changed. ' . $safety['message']);
        }

        $import = new Process(
            [
                $this->binary('mariadb', 'mysql'),
                '--host=' . trim((string)$project['db_host']),
                '--port=' . (int)($project['db_port'] ?: 3306),
                '--user=' . trim((string)$project['db_user']),
                trim((string)$project['db_name']),
            ],
            null,
            ['MYSQL_PWD' => $this->cipher->decrypt((string)($project['db_password'] ?? ''))],
            self::read($file),
            self::TIMEOUT
        );

        try {
            $import->run();
        } catch (ProcessTimedOutException) {
            return $fail('The import timed out, the database may be incomplete.', $safety['file']);
        }

        if (!$import->isSuccessful()) {
            $this->logger->warning('TypoVigil: database restore failed', [
                'project' => $project['uid'] ?? 0,
                'stderr' => substr($import->getErrorOutput(), 0, 500),
            ]);

            return $fail('The import failed, the database may be incomplete — see the log.', $safety['file']);
        }

        return ['success' => true, 'safetyFile' => $safety['file'], 'message' => 'Database restored from ' . $name . '.'];
    }

    /** mariadb-dump and mysqldump end a finished dump with this comment. */
    public static function isCompleteDump(string $file): bool
    {
        $tail = '';
        try {
            foreach (self::read($file) as $chunk) {
                $tail = substr($tail . $chunk, -200);
            }
        } catch (\RuntimeException) {
            return false;
        }

        return str_contains($tail, '-- Dump completed');
    }

    /**
     * @return \Generator<string>
     */
    private static function read(string $file): \Generator
    {
        $handle = gzopen($file, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Cannot read ' . $file);
        }
        try {
            while (!gzeof($handle)) {
                $chunk = @gzread($handle, 65536);
                if ($chunk === false) {
                    throw new \RuntimeException('Damaged file ' . $file);
                }
                yield $chunk;
            }
        } finally {
            gzclose($handle);
        }
    }

    /**
     * Where dumps are written. Configurable so the directory can later be a
     * mounted volume without touching this code.
     */
    private function directory(): string
    {
        try {
            $configured = trim((string)$this->extensionConfiguration->get('typovigil', 'backupDirectory'));
        } catch (\Throwable) {
            $configured = '';
        }

        $directory = $configured !== '' ? $configured : self::DEFAULT_DIRECTORY;

        return str_starts_with($directory, '/')
            ? $directory
            : rtrim((string)getenv('TYPO3_PATH_APP') ?: getcwd(), '/') . '/' . $directory;
    }

    /**
     * mariadb-dump on current images, mysqldump on older ones — which one
     * exists is not worth a configuration field.
     */
    private function binary(string ...$candidates): string
    {
        foreach ($candidates as $binary) {
            $which = new Process(['which', $binary]);
            $which->run();
            if ($which->isSuccessful()) {
                return trim($which->getOutput());
            }
        }

        return $candidates[array_key_last($candidates)];
    }

    public static function humanSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }

        return round($bytes / 1024) . ' KB';
    }
}
