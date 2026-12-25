<?php

declare(strict_types=1);

namespace Maidemde\Typovigil\Service;

/**
 * What has to happen on a monitored installation, ready to paste.
 */
final readonly class AgentSetup
{
    private const REPOSITORY = 'https://github.com/maidem/typovigil-agent';

    /**
     * Shell command that installs the agent, connects it and sends the first report.
     */
    public static function command(string $hubUrl, string $token): string
    {
        return implode(" && \\\n", [
            'composer config repositories.typovigil-agent vcs ' . self::REPOSITORY,
            // The connect command exists since 2.2.
            "composer require 'maidemde/typovigil-agent:^2.2'",
            'vendor/bin/typo3 extension:setup',
            sprintf('vendor/bin/typo3 typovigil-agent:connect %s %s', escapeshellarg($hubUrl), escapeshellarg($token)),
        ]);
    }

    /**
     * The same connection as environment variables, for container deploys.
     */
    public static function environment(string $hubUrl, string $token): string
    {
        return sprintf("TYPOVIGIL_AGENT_HUB_URL=%s\nTYPOVIGIL_AGENT_TOKEN=%s", $hubUrl, $token);
    }
}
