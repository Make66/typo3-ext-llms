<?php

declare(strict_types=1);

namespace Taketool\Llms\Event;

use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

final class ModifyLlmsTxtSourcesEvent
{
    /**
     * @param list<int> $excludedPages
     * @param list<array{uid: int, children: bool}> $optionalSources
     */
    public function __construct(
        private readonly Site $site,
        private readonly SiteLanguage $language,
        private int $levels,
        private array $excludedPages,
        private array $optionalSources,
    ) {}

    public function getSite(): Site
    {
        return $this->site;
    }

    public function getLanguage(): SiteLanguage
    {
        return $this->language;
    }

    public function getLevels(): int
    {
        return $this->levels;
    }

    public function setLevels(int $levels): void
    {
        $this->levels = $levels;
    }

    /**
     * @return list<int>
     */
    public function getExcludedPages(): array
    {
        return $this->excludedPages;
    }

    /**
     * @param list<int> $excludedPages
     */
    public function setExcludedPages(array $excludedPages): void
    {
        $this->excludedPages = array_values(array_map(intval(...), $excludedPages));
    }

    /**
     * @return list<array{uid: int, children: bool}>
     */
    public function getOptionalSources(): array
    {
        return $this->optionalSources;
    }

    /**
     * @param list<array{uid: int, children: bool}> $optionalSources
     */
    public function setOptionalSources(array $optionalSources): void
    {
        $this->optionalSources = array_values($optionalSources);
    }

    public function addOptionalSource(int $pageUid, bool $children = false): void
    {
        $this->optionalSources[] = ['uid' => $pageUid, 'children' => $children];
    }
}
