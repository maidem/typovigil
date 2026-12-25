<?php

declare(strict_types=1);

namespace Maidemde\Typovigil\Command;

use Maidemde\Typovigil\Domain\Repository\ProjectRepository;
use Maidemde\Typovigil\Service\DatabaseBackupService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lists a project's dumps and loads one back.
 *
 * Console only on purpose: this overwrites a live database, which should not
 * be one click away.
 */
final class RestoreBackupCommand extends Command
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly DatabaseBackupService $backups,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('project', InputArgument::REQUIRED, 'UID of the tx_typovigil_project record')
            ->addArgument('file', InputArgument::OPTIONAL, 'Backup file name; omit to list them')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $project = $this->projects->findByUid((int)$input->getArgument('project'));
        if ($project === null) {
            $io->error('Project not found.');

            return Command::FAILURE;
        }

        $name = (string)$input->getArgument('file');
        if ($name === '') {
            $files = $this->backups->listBackups((int)$project['uid']);
            if ($files === []) {
                $io->writeln('No backups for this project.');
            }
            foreach ($files as $file) {
                $io->writeln(basename($file) . '  ' . DatabaseBackupService::humanSize((int)filesize($file)));
            }

            return Command::SUCCESS;
        }

        $question = sprintf('Overwrite database "%s" of "%s" with %s?', $project['db_name'], $project['title'], $name);
        // Without a terminal the default "no" applies, so scripts need --force.
        if (!$input->getOption('force') && !$io->confirm($question, false)) {
            $io->writeln('Nothing was changed.');

            return Command::FAILURE;
        }

        $result = $this->backups->restore($project, $name);
        if ($result['safetyFile'] !== '') {
            $io->writeln('State before the restore: ' . basename($result['safetyFile']));
        }
        if (!$result['success']) {
            $io->error($result['message']);

            return Command::FAILURE;
        }
        $io->success($result['message']);

        return Command::SUCCESS;
    }
}
