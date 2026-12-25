<?php

declare(strict_types=1);

/**
 * Self-check for the text people paste into a shell on a monitored site.
 *
 * Run it with
 *   ddev exec php packages/typovigil/Tests/AgentSetupTest.php
 */

require_once __DIR__ . '/../Classes/Service/AgentSetup.php';

use Maidemde\Typovigil\Service\AgentSetup;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$command = AgentSetup::command('https://hub.example.org', 'abc123');
check(str_ends_with($command, "typovigil-agent:connect 'https://hub.example.org' 'abc123'"), 'command ends with the connect call');
check(substr_count($command, " && \\\n") === 3, 'a failing step stops the ones after it');

// The host comes from the request, so it must not be able to break out of the command.
$hostile = AgentSetup::command('https://x/$(id)', "a'b");
check(str_contains($hostile, "'https://x/\$(id)' 'a'\\''b'"), 'arguments are quoted');

check(
    AgentSetup::environment('https://hub.example.org', 'abc123')
        === "TYPOVIGIL_AGENT_HUB_URL=https://hub.example.org\nTYPOVIGIL_AGENT_TOKEN=abc123",
    'environment block'
);

echo "OK\n";
