<?php

declare(strict_types=1);

/**
 * A new agent report must not wipe what the last check found, and alerts are
 * derived from exactly that. Standalone: `php PackageCarryOverTest.php`.
 */

$classes = __DIR__ . '/../Classes/';
require_once $classes . 'Domain/Severity.php';
require_once $classes . 'Service/SeverityResolver.php';
require_once $classes . 'Service/PackageCarryOver.php';

use Maidemde\Typovigil\Service\PackageCarryOver;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function row(string $version, array $values = [], bool $core = false): array
{
    return $values + [
        'composer_name' => $core ? 'typo3/cms-core' : 'acme/news',
        'extension_key' => 'news',
        'installed_version' => $version,
        'latest_version' => '',
        'severity' => 'ok',
        'advisory_json' => '',
        'checked_at' => 0,
        'is_core' => $core ? 1 : 0,
    ];
}

$found = [
    'latest_version' => '2.0.0',
    'severity' => 'critical',
    'advisory_json' => '[{"affectedVersions":">=1.0.0,<1.5.0"}]',
    'checked_at' => 100,
    'ai_report_status' => 'approved',
];

$same = PackageCarryOver::apply([row('1.0.0', $found)], [row('1.0.0')])[0];
check($same['severity'] === 'critical' && $same['checked_at'] === 100, 'same version keeps the finding');
check($same['ai_report_status'] === 'approved', 'same version keeps the AI report');

$patched = PackageCarryOver::apply([row('1.0.0', $found)], [row('1.5.0')])[0];
check($patched['severity'] === 'outdated', 'a fixed version is re-judged');
check(!isset($patched['ai_report_status']), 'the approval does not carry to another version');

$stillHit = PackageCarryOver::apply([row('1.0.0', $found)], [row('1.2.0')])[0];
check($stillHit['severity'] === 'critical', 'a still affected version stays critical');

$core = ['latest_version' => '14.3.9', 'severity' => 'critical'];
$partly = PackageCarryOver::apply([row('14.3.1', $core, true)], [row('14.3.5', [], true)])[0];
check($partly['severity'] === 'critical', 'core below the newest release waits for the check');
$full = PackageCarryOver::apply([row('14.3.1', $core, true)], [row('14.3.9', [], true)])[0];
check($full['severity'] === 'ok', 'core on the newest release is ok');

check(PackageCarryOver::apply([], [row('1.0.0')])[0]['severity'] === 'ok', 'a new package is left alone');

echo "PackageCarryOver: all checks passed\n";
