<?php

declare(strict_types=1);

namespace Maidemde\TypovigilSitepackage\ViewHelpers;

use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Whether an optional extension is installed, e.g. demo_login.
 */
final class ExtensionLoadedViewHelper extends AbstractViewHelper
{
    public function initializeArguments(): void
    {
        $this->registerArgument('key', 'string', 'Extension key', true);
    }

    public function render(): bool
    {
        return ExtensionManagementUtility::isLoaded($this->arguments['key']);
    }
}
