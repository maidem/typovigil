<?php

declare(strict_types=1);

namespace Maidemde\Typovigil\Service;

use Maidemde\Typovigil\Domain\Severity;

/**
 * Moves the results of the last check over to a freshly reported package list.
 *
 * Severity, advisories and AI report belong to the hub, not to the agent. A
 * report replaces the rows wholesale, so they have to be copied across.
 */
final class PackageCarryOver
{
    private const CHECK_FIELDS = ['latest_version', 'severity', 'advisory_json', 'checked_at'];
    private const AI_FIELDS = ['ai_report_json', 'ai_report_status', 'ai_report_created_at', 'ai_report_subject'];

    /**
     * @param list<array<string, mixed>> $stored rows as they are now
     * @param list<array<string, mixed>> $reported rows built from the report
     * @return list<array<string, mixed>>
     */
    public static function apply(array $stored, array $reported): array
    {
        $known = [];
        foreach ($stored as $row) {
            $known[self::identity($row)] = $row;
        }

        $resolver = new SeverityResolver();
        foreach ($reported as &$package) {
            $old = $known[self::identity($package)] ?? null;
            if ($old === null) {
                continue;
            }

            foreach (self::CHECK_FIELDS as $field) {
                $package[$field] = $old[$field] ?? $package[$field];
            }

            if ((string)$old['installed_version'] === (string)$package['installed_version']) {
                // An AI report and its approval are about exactly this version.
                foreach (self::AI_FIELDS as $field) {
                    if (isset($old[$field])) {
                        $package[$field] = $old[$field];
                    }
                }
                continue;
            }

            $installed = (string)$package['installed_version'];
            $latest = (string)$package['latest_version'];
            if (!(int)$package['is_core']) {
                $package['severity'] = $resolver->resolve($installed, $latest, self::storedAdvisories($package))->value;
            } elseif ($latest !== '' && version_compare($resolver->normalize($installed), $latest, '>=')) {
                // Core findings cannot be re-judged without the release list, so
                // anything short of the newest release waits for the next check.
                $package['severity'] = Severity::Ok->value;
            }
        }
        unset($package);

        return $reported;
    }

    /**
     * @param array<string, mixed> $package
     * @return list<array<string, mixed>>
     */
    public static function storedAdvisories(array $package): array
    {
        $decoded = json_decode((string)($package['advisory_json'] ?? ''), true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function identity(array $row): string
    {
        return (string)($row['composer_name'] ?? '') ?: 'ext:' . (string)($row['extension_key'] ?? '');
    }
}
