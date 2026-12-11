<?php

declare(strict_types=1);

namespace Taketool\Llms\Storage;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class FullTextStorage
{
    public const FILE_NAME = 'llms-full.txt';
    private const DIRECTORY = 'llms';

    public function exists(Site $site, SiteLanguage $language): bool
    {
        return is_file($this->path($site, $language));
    }

    public function read(Site $site, SiteLanguage $language): ?string
    {
        $path = $this->path($site, $language);
        if (!is_file($path)) {
            return null;
        }
        $content = file_get_contents($path);
        return $content === false ? null : $content;
    }

    public function write(Site $site, SiteLanguage $language, string $content): void
    {
        $path = $this->path($site, $language);
        GeneralUtility::mkdir_deep(dirname($path));
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporary, $content) === false || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('Cannot write ' . $path, 1765480001);
        }
        GeneralUtility::fixPermissions($path);
    }

    public function remove(Site $site, SiteLanguage $language): void
    {
        $path = $this->path($site, $language);
        if (is_file($path)) {
            unlink($path);
        }
    }

    public function path(Site $site, SiteLanguage $language): string
    {
        $name = preg_replace('/[^a-z0-9_-]/i', '_', $site->getIdentifier()) . '-' . $language->getLanguageId() . '.txt';
        return Environment::getVarPath() . '/' . self::DIRECTORY . '/' . $name;
    }
}
