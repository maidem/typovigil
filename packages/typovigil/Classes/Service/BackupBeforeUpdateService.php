<?php

declare(strict_types=1);

namespace Maidemde\Typovigil\Service;

use Maidemde\Typovigil\Domain\Repository\ProjectRepository;

/**
 * Takes a project's backup — the one the update button waits for.
 *
 * The database is dumped by TypoVigil itself (DatabaseBackupService), on the
 * spot: "press the button, then you may update" must not depend on a scheduled
 * backup somewhere else. Files are not backed up yet.
 *
 * A project needs the database credentials for this. Without them the backup
 * fails, and with it the update — deliberately: an update with no way back is
 * exactly what this is meant to prevent.
 */
final readonly class BackupBeforeUpdateService
{
    public function __construct(
        private ProjectRepository $projects,
        private DatabaseBackupService $databaseBackup,
    ) {}

    /**
     * @return array{
     *     linked: bool,
     *     databaseDumped: bool,
     *     secured: bool,
     *     message: string,
     * }
     */
    public function run(int $projectUid): array
    {
        $project = $this->projects->findByUid($projectUid);
        if ($project === null) {
            return self::failure('Project not found.');
        }

        // The database is what a TYPO3 update can actually break, so a
        // project that cannot be dumped cannot be backed up at all.
        if (!DatabaseBackupService::isConfigured($project)) {
            $this->projects->updateProject($projectUid, ['backup_progress' => '']);

            return self::failure('No database credentials on this project — fill them in on its Database tab.');
        }

        $this->projects->updateProject($projectUid, ['backup_progress' => 'dumping']);
        $dump = $this->databaseBackup->run($project);

        $secured = $dump['success'];
        $status = 'database:' . ($secured ? 'dumped' : 'failed');

        $values = [
            'last_backup_at' => time(),
            'last_backup_status' => $status,
            'backup_progress' => $secured ? 'done' : 'failed',
        ];

        // Only a successful backup records the state it covers — that
        // fingerprint is what unlocks the update button, so a half-failed run
        // must not leave one behind. See RequestUpdateService.
        if ($secured) {
            $values['last_backup_state'] = RequestUpdateService::packageState(
                $this->projects->findPackagesByProject($projectUid)
            );
        }

        $this->projects->updateProject($projectUid, $values);

        return [
            'linked' => true,
            'databaseDumped' => $secured,
            'secured' => $secured,
            'message' => $secured
                ? $dump['message'] . ' Ready to update.'
                : 'Not backed up: ' . $status . '. ' . $dump['message'],
        ];
    }

    /**
     * @return array{linked: bool, databaseDumped: bool, secured: bool, message: string}
     */
    private static function failure(string $message): array
    {
        return [
            'linked' => false,
            'databaseDumped' => false,
            'secured' => false,
            'message' => $message,
        ];
    }
}
