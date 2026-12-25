<?php

declare(strict_types=1);

namespace Maidemde\Typovigil\Service;

use Maidemde\Typovigil\Domain\Repository\ProjectRepository;
use Maidemde\Typovigil\Domain\Severity;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Mail\MailMessage;

/**
 * Mails the agency about new critical findings and agents that went silent.
 *
 * One digest per run, and each finding only once: what was already mailed is
 * remembered on the project. A finding that disappears and comes back is news
 * again.
 */
final readonly class AlertService
{
    public function __construct(
        private ProjectRepository $projects,
        private MailerInterface $mailer,
        private ExtensionConfiguration $extensionConfiguration,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return string one line for the console
     */
    public function run(): string
    {
        $recipients = $this->recipients();
        if ($recipients === []) {
            return 'Alerts: no recipient configured';
        }

        $states = [];
        $sections = [];
        $count = 0;
        foreach ($this->projects->findAll() as $project) {
            if ((int)($project['hidden'] ?? 0) === 1) {
                continue;
            }
            $uid = (int)$project['uid'];
            $findings = self::findings($project, $this->projects->findPackagesByProject($uid), time());
            $mailed = json_decode((string)($project['alert_state'] ?? ''), true);
            $new = array_diff_key($findings, array_flip(is_array($mailed) ? $mailed : []));

            $states[$uid] = json_encode(array_keys($findings), JSON_THROW_ON_ERROR);
            if ($new !== []) {
                $count += count($new);
                $sections[] = trim((string)$project['title'] . ' ' . (string)($project['site_url'] ?? ''))
                    . "\n- " . implode("\n- ", $new);
            }
        }

        if ($sections !== []) {
            try {
                $this->send($recipients, $count, implode("\n\n", $sections));
            } catch (\Throwable $e) {
                // Nothing is marked as mailed, so the next run tries again.
                $this->logger->error('TypoVigil: cannot send alert mail', ['exception' => $e->getMessage()]);

                return 'Alerts: sending failed: ' . $e->getMessage();
            }
        }

        foreach ($states as $uid => $state) {
            $this->projects->updateProject($uid, ['alert_state' => $state]);
        }

        return sprintf('Alerts: %d new finding(s) mailed', $count);
    }

    /**
     * @param array<string, mixed> $project
     * @param list<array<string, mixed>> $packages
     * @return array<string, string> stable key => line in the mail
     */
    public static function findings(array $project, array $packages, int $now): array
    {
        $findings = [];

        // A project that never reported is still being set up, not silent.
        $lastReport = (int)($project['last_report_at'] ?? 0);
        if ($lastReport > 0 && $now - $lastReport > StatusReportService::STALE_AFTER_SECONDS) {
            $findings['stale'] = 'Agent meldet sich nicht mehr, letzte Meldung ' . date('d.m.Y H:i', $lastReport);
        }

        foreach ($packages as $package) {
            if (($package['severity'] ?? '') !== Severity::Critical->value) {
                continue;
            }
            $name = (string)($package['composer_name'] ?: $package['extension_key']);
            $installed = (string)$package['installed_version'];
            $latest = (string)($package['latest_version'] ?? '');
            $findings['critical|' . $name . '|' . $installed] = 'Kritisch: ' . $name . ' ' . $installed
                . ($latest !== '' ? ' (aktuell: ' . $latest . ')' : '');
        }

        return $findings;
    }

    /**
     * @param list<string> $recipients
     */
    private function send(array $recipients, int $count, string $text): void
    {
        $from = (string)(getenv('TYPOVIGIL_MAIL_FROM')
            ?: ($GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress'] ?? '')
            ?: $recipients[0]);
        $hub = rtrim((string)getenv('TYPOVIGIL_BASE_URL'), '/');

        $mail = new MailMessage();
        $mail->from(new Address($from, 'TypoVigil'))
            ->to(...$recipients)
            ->subject(sprintf('TypoVigil: %d neue Meldung(en)', $count))
            ->text($text . ($hub !== '' ? "\n\n" . $hub . '/typo3/' : '') . "\n");

        $this->mailer->send($mail);
    }

    /**
     * ENV first, for the same reason as in EdenAiClient: in a container the
     * extension configuration does not survive a deploy.
     *
     * @return list<string>
     */
    private function recipients(): array
    {
        $configured = (string)getenv('TYPOVIGIL_ALERT_EMAIL');
        if ($configured === '') {
            try {
                $configured = (string)$this->extensionConfiguration->get('typovigil', 'alertEmail');
            } catch (\Throwable) {
                $configured = '';
            }
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $configured)),
            static fn(string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) !== false
        ));
    }
}
