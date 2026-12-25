<?php

declare(strict_types=1);

namespace Maidemde\TypovigilSitepackage\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Fills an empty hub with everything it needs: portal, login page, folders
 * for projects and customers, agency group.
 *
 * Does nothing as soon as a single page exists, so it can run on every
 * container start without ever touching a hub that is in use.
 *
 * The records get the uids that the versioned configuration already refers to
 * (site configuration, layout, settings.yaml, extension configuration)
 * instead of the other way round: config/system is rebuilt from the image on
 * every deploy, a value written there now would be gone after the next one.
 */
final class SetupCommand extends Command
{
    private const PAGE_ROOT = 1;
    private const PAGE_LOGIN = 2;
    private const PAGE_STATUS = 3;
    private const DOKTYPE_PAGE = 1;
    private const DOKTYPE_FOLDER = 254;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly ExtensionConfiguration $extensionConfiguration,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pages = $this->connectionPool->getConnectionForTable('pages');
        // Connection::count() applies no restrictions, so hidden and deleted pages count too.
        if ($pages->count('uid', 'pages', []) > 0) {
            $output->writeln('Pages exist already, nothing to do.');

            return Command::SUCCESS;
        }

        $projectFolder = (int)$this->extensionConfiguration->get('typovigil', 'projectStoragePid');
        $agencyGroup = (int)$this->extensionConfiguration->get('typovigil', 'agencyFeGroupId');
        if ($projectFolder <= self::PAGE_STATUS || $agencyGroup <= 0) {
            $output->writeln(sprintf(
                '<error>Set projectStoragePid (above %d) and agencyFeGroupId in the extension configuration of typovigil first.</error>',
                self::PAGE_STATUS
            ));

            return Command::FAILURE;
        }

        // All or nothing: a half-filled page tree would count as "in use" on the next run.
        $pages->transactional(function (Connection $connection) use ($projectFolder, $agencyGroup): void {
            $this->page($connection, 0, 'TypoVigil', '/', ['uid' => self::PAGE_ROOT, 'is_siteroot' => 1]);
            $this->page($connection, 1, 'Login', '/login', ['uid' => self::PAGE_LOGIN, 'nav_hide' => 1]);
            $this->page($connection, 1, 'Meine Installationen', '/status', ['uid' => self::PAGE_STATUS, 'nav_hide' => 1]);
            $this->page($connection, 1, 'Projekte', '/projekte', ['uid' => $projectFolder, 'doktype' => self::DOKTYPE_FOLDER]);
            $customerFolder = $this->page($connection, 1, 'Kunden', '/kunden', ['doktype' => self::DOKTYPE_FOLDER]);

            $this->content($connection, self::PAGE_ROOT, ['CType' => 'typovigilsitepackage_portal']);
            $this->content($connection, self::PAGE_STATUS, ['CType' => 'typovigilsitepackage_portal']);
            $this->content($connection, self::PAGE_LOGIN, [
                'CType' => 'felogin_login',
                'pi_flexform' => $this->loginFlexForm($customerFolder),
            ]);

            // The footer links to both. Their text is up to whoever runs this hub.
            foreach (['Impressum' => '/impressum', 'Datenschutzerklärung' => '/datenschutz'] as $title => $slug) {
                $pid = $this->page($connection, 1, $title, $slug, ['nav_hide' => 1]);
                $this->content($connection, $pid, [
                    'CType' => 'text',
                    'header' => $title,
                    'bodytext' => '<p>Dieser Text muss noch ergänzt werden.</p>',
                ]);
            }

            $connection->insert('fe_groups', [
                'uid' => $agencyGroup,
                'pid' => $customerFolder,
                'tstamp' => time(),
                'crdate' => time(),
                'title' => 'Agentur (sieht alle Projekte)',
            ]);
        });

        $output->writeln('Hub is ready: pages, login, folders and agency group created.');

        return Command::SUCCESS;
    }

    /**
     * @param array<string, int> $fields
     */
    private function page(Connection $connection, int $pid, string $title, string $slug, array $fields): int
    {
        $connection->insert('pages', $fields + [
            'pid' => $pid,
            'tstamp' => time(),
            'crdate' => time(),
            'sorting' => ($connection->count('uid', 'pages', ['pid' => $pid]) + 1) * 256,
            'doktype' => self::DOKTYPE_PAGE,
            'title' => $title,
            'slug' => $slug,
        ]);

        return $fields['uid'] ?? (int)$connection->lastInsertId();
    }

    /**
     * @param array<string, string> $fields
     */
    private function content(Connection $connection, int $pid, array $fields): void
    {
        $connection->insert('tt_content', $fields + [
            'pid' => $pid,
            'tstamp' => time(),
            'crdate' => time(),
            'sorting' => 256,
        ]);
    }

    /**
     * CustomerStorageService reads the customer folder back from here.
     */
    private function loginFlexForm(int $customerFolder): string
    {
        return <<<XML
            <?xml version="1.0" encoding="utf-8" standalone="yes" ?>
            <T3FlexForms>
                <data>
                    <sheet index="sDEF">
                        <language index="lDEF">
                            <field index="settings.pages">
                                <value index="vDEF">{$customerFolder}</value>
                            </field>
                        </language>
                    </sheet>
                </data>
            </T3FlexForms>
            XML;
    }
}
