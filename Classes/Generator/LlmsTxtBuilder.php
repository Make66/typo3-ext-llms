<?php

declare(strict_types=1);

namespace Taketool\Llms\Generator;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Taketool\Llms\Converter\HtmlToMarkdown;
use Taketool\Llms\Event\ModifyLlmsTxtSourcesEvent;
use Taketool\Llms\Storage\FullTextStorage;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspectFactory;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Context\VisibilityAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\LinkHandling\LinkService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Type\Bitmask\PageTranslationVisibility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class LlmsTxtBuilder implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public const DEFAULT_LEVELS = 3;
    public const MAX_BYTES = 50000;
    private const NOTE_LENGTH = 150;
    private const LISTED_DOKTYPES = [
        PageRepository::DOKTYPE_DEFAULT,
        PageRepository::DOKTYPE_LINK,
        PageRepository::DOKTYPE_SHORTCUT,
    ];
    private const LLL = 'LLL:EXT:llms/Resources/Private/Language/locallang.xlf:';

    private Site $site;
    private SiteLanguage $language;
    private PageRepository $pageRepository;
    private int $pageType = 0;
    /** @var array<int, true> */
    private array $excluded = [];
    /** @var array<string, string> */
    private array $tags = [];
    /** @var array<string, true> */
    private array $renderedUrls = [];

    public function __construct(
        private readonly LinkService $linkService,
        private readonly LanguageServiceFactory $languageServiceFactory,
        private readonly HtmlToMarkdown $htmlToMarkdown,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly FullTextStorage $fullTextStorage,
    ) {}

    /**
     * @return array{content: string, tags: list<string>}
     */
    public function build(Site $site, SiteLanguage $language): array
    {
        $index = $this->collectIndex($site, $language);
        $optional = $index['optional'];
        if ((bool)$site->getSettings()->get('llms.full.enable', false) && $this->fullTextStorage->exists($site, $language)) {
            $languageService = $this->languageServiceFactory->createFromSiteLanguage($language);
            $label = $languageService->sL(self::LLL . 'fullText.title') ?: 'Full text of all pages';
            $note = $languageService->sL(self::LLL . 'fullText.note');
            array_unshift($optional, [
                'uid' => 0,
                'targetUid' => 0,
                'title' => $label,
                'url' => $this->absolute(rtrim($language->getBase()->getPath(), '/') . '/' . FullTextStorage::FILE_NAME),
                'note' => $note,
                'external' => false,
                'children' => [],
            ]);
        }

        $levels = $index['levels'];
        do {
            $this->renderedUrls = [];
            $content = $index['header'] . $this->renderMenu(self::prune($index['menu'], $levels)) . $this->renderOptional($optional);
        } while (strlen($content) > self::MAX_BYTES && --$levels >= 1);
        if ($levels < $index['levels']) {
            $this->logger?->notice('llms.txt of site "{site}" exceeds {max} bytes, menu reduced from {wanted} to {levels} levels', [
                'site' => $site->getIdentifier(),
                'max' => self::MAX_BYTES,
                'wanted' => $index['levels'],
                'levels' => max(1, $levels),
            ]);
        }

        return ['content' => rtrim($content) . "\n", 'tags' => $index['tags']];
    }

    /**
     * @return array{header: string, menu: list<array>, optional: list<array>, levels: int, tags: list<string>}
     */
    public function collectIndex(Site $site, SiteLanguage $language): array
    {
        $this->site = $site;
        $this->language = $language;
        $this->tags = [];
        $context = clone GeneralUtility::makeInstance(Context::class);
        $context->setAspect('language', LanguageAspectFactory::createFromSiteLanguage($language));
        $context->setAspect('visibility', new VisibilityAspect());
        $context->setAspect('frontend.user', new UserAspect());
        $context->setAspect('backend.user', new UserAspect());
        $context->setAspect('workspace', new WorkspaceAspect(0));
        $this->pageRepository = GeneralUtility::makeInstance(PageRepository::class, $context);

        $settings = $site->getSettings();
        $rootPageId = $site->getRootPageId();
        $this->addTag($rootPageId);
        $rootPage = $this->pageRepository->getPage($rootPageId);

        $this->pageType = max(0, (int)$settings->get('llms.pageType', 0));

        $event = $this->eventDispatcher->dispatch(new ModifyLlmsTxtSourcesEvent(
            $site,
            $language,
            max(0, (int)$settings->get('llms.levels', 0)),
            GeneralUtility::intExplode(',', (string)$settings->get('llms.excludePages', ''), true),
            array_map(
                static fn(int $uid): array => ['uid' => $uid, 'children' => false],
                GeneralUtility::intExplode(',', (string)$settings->get('llms.optionalPages', ''), true)
            ),
        ));
        $levels = $event->getLevels() > 0 ? $event->getLevels() : self::DEFAULT_LEVELS;
        $this->excluded = array_fill_keys($event->getExcludedPages(), true);
        $optional = (bool)$settings->get('llms.optional', true) ? $this->collectOptional($event->getOptionalSources()) : [];
        foreach ($optional as $node) {
            $this->excluded[$node['uid']] = true;
        }

        return [
            'header' => $this->renderHeader($rootPage),
            'menu' => $this->collect($rootPageId, 1, $levels),
            'optional' => $optional,
            'levels' => $levels,
            'tags' => array_values($this->tags),
        ];
    }

    /**
     * @param list<array> $nodes
     * @return list<array>
     */
    private static function prune(array $nodes, int $levels): array
    {
        return array_map(
            static fn(array $node): array => ['children' => $levels > 1 ? self::prune($node['children'], $levels - 1) : []] + $node,
            $nodes
        );
    }

    private function renderHeader(array $rootPage): string
    {
        $settings = $this->site->getSettings();
        $title = $this->oneLine((string)$settings->get('llms.title', ''));
        if ($title === '') {
            $title = $this->oneLine($this->language->getWebsiteTitle());
        }
        if ($title === '') {
            $title = $this->oneLine((string)($rootPage['title'] ?? $this->site->getIdentifier()));
        }
        $out = '# ' . $title . "\n\n";

        $summary = trim((string)$settings->get('llms.summary', ''));
        if ($summary === '') {
            $summary = trim((string)($rootPage['description'] ?? ''));
        }
        if ($summary !== '') {
            $lines = preg_split('/\R/u', $summary) ?: [];
            $out .= implode("\n", array_map(static fn(string $line): string => rtrim('> ' . trim($line)), $lines)) . "\n\n";
        }

        $details = $this->htmlToMarkdown->convert(
            (string)$settings->get('llms.details', ''),
            $this->resolveHref(...)
        );
        if ($details !== '') {
            $out .= $details . "\n\n";
        }
        return $out;
    }

    /**
     * @return list<array{uid: int, title: string, url: string, note: string, children: list<array>}>
     */
    private function collect(int $parentUid, int $level, int $maxLevel): array
    {
        $this->addTag($parentUid);
        $nodes = [];
        foreach ($this->pageRepository->getMenu($parentUid) as $page) {
            $uid = (int)$page['uid'];
            if (isset($this->excluded[$uid]) || !empty($page['nav_hide']) || !empty($page['no_index']) || !$this->isVisibleInLanguage($page)) {
                continue;
            }
            $doktype = (int)$page['doktype'];
            if ($doktype === PageRepository::DOKTYPE_SPACER) {
                array_push($nodes, ...$this->collect($uid, $level, $maxLevel));
                continue;
            }
            if (!in_array($doktype, self::LISTED_DOKTYPES, true)) {
                continue;
            }
            $node = $this->buildNode($page);
            if ($node === null) {
                continue;
            }
            if ($level < $maxLevel && $doktype !== PageRepository::DOKTYPE_LINK) {
                $node['children'] = $this->collect($uid, $level + 1, $maxLevel);
            }
            $nodes[] = $node;
        }
        return $nodes;
    }

    /**
     * @return list<array{uid: int, title: string, url: string, note: string, children: list<array>}>
     */
    /**
     * @param list<array{uid: int, children: bool}> $sources
     * @return list<array{uid: int, title: string, url: string, note: string, children: list<array>}>
     */
    private function collectOptional(array $sources): array
    {
        $nodes = [];
        foreach ($sources as $source) {
            $uid = (int)$source['uid'];
            $this->addTag($uid);
            $pages = $source['children'] ? $this->pageRepository->getMenu($uid) : [$this->pageRepository->getPage($uid)];
            foreach ($pages as $page) {
                if ($page === [] || isset($nodes[(int)$page['uid']]) || !$this->isVisibleInLanguage($page)
                    || !in_array((int)$page['doktype'], self::LISTED_DOKTYPES, true)
                ) {
                    continue;
                }
                $node = $this->buildNode($page);
                if ($node !== null) {
                    $nodes[$node['uid']] = $node;
                }
            }
        }
        return array_values($nodes);
    }

    private function buildNode(array $page): ?array
    {
        $link = $this->pageUrl($page);
        if ($link === null) {
            return null;
        }
        $uid = (int)$page['uid'];
        $this->addTag($uid);
        return [
            'uid' => $uid,
            'targetUid' => $link['target'],
            'title' => $this->oneLine((string)($page['nav_title'] ?: $page['title'])),
            'url' => $link['url'],
            'note' => $this->note($page),
            'external' => (int)$page['doktype'] === PageRepository::DOKTYPE_LINK,
            'children' => [],
        ];
    }

    /**
     * @return array{url: string, target: int}|null
     */
    private function pageUrl(array $page): ?array
    {
        $doktype = (int)$page['doktype'];
        if ($doktype === PageRepository::DOKTYPE_LINK) {
            $url = trim((string)($page['url'] ?? ''));
            return $url === '' ? null : ['url' => $this->absolute($url), 'target' => 0];
        }
        $targetUid = (int)$page['uid'];
        if ($doktype === PageRepository::DOKTYPE_SHORTCUT) {
            try {
                $target = $this->pageRepository->resolveShortcutPage($page);
            } catch (\Throwable $e) {
                $this->logger?->warning('llms.txt: shortcut page {uid} cannot be resolved: {message}', ['uid' => $targetUid, 'message' => $e->getMessage()]);
                return null;
            }
            if (!isset($target['_SHORTCUT_ORIGINAL_PAGE_UID'])) {
                return null;
            }
            $targetUid = (int)$target['uid'];
            $this->addTag($targetUid);
        }
        $url = $this->pageLink($targetUid);
        return $url === null ? null : ['url' => $url, 'target' => $targetUid];
    }

    private function pageLink(int $pageUid, string $fragment = ''): ?string
    {
        try {
            $parameters = ['_language' => $this->language];
            if ($this->pageType > 0) {
                $parameters['type'] = $this->pageType;
            }
            $uri = $this->site->getRouter()->generateUri($pageUid, $parameters, $fragment);
            return (string)$uri;
        } catch (\Throwable $e) {
            $this->logger?->warning('llms.txt: no URL for page {uid} in site "{site}": {message}', [
                'uid' => $pageUid,
                'site' => $this->site->getIdentifier(),
                'message' => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function resolveHref(string $href): ?string
    {
        if (!str_starts_with($href, 't3://')) {
            return preg_match('#^(https?:|mailto:|tel:|/)#i', $href) ? $this->absolute($href) : null;
        }
        try {
            $link = $this->linkService->resolve($href);
        } catch (\Throwable $e) {
            $this->logger?->warning('llms.txt: link "{href}" in llms.details cannot be resolved: {message}', ['href' => $href, 'message' => $e->getMessage()]);
            return null;
        }
        return match ($link['type'] ?? '') {
            LinkService::TYPE_PAGE => $this->pageLink((int)($link['pageuid'] ?? 0), (string)($link['fragment'] ?? '')),
            LinkService::TYPE_URL => (string)($link['url'] ?? '') ?: null,
            LinkService::TYPE_EMAIL => 'mailto:' . ($link['email'] ?? ''),
            LinkService::TYPE_TELEPHONE => 'tel:' . ($link['telephone'] ?? ''),
            LinkService::TYPE_FILE => ($link['file'] ?? null) instanceof File && ($publicUrl = $link['file']->getPublicUrl()) !== null
                ? $this->absolute($publicUrl)
                : null,
            default => null,
        };
    }

    private function absolute(string $url): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            return $url;
        }
        $base = $this->site->getBase();
        $origin = $base->getHost() !== '' ? ($base->getScheme() ?: 'https') . '://' . $base->getHost() . ($base->getPort() ? ':' . $base->getPort() : '') : '';
        return $origin . '/' . ltrim($url, '/');
    }

    private function isVisibleInLanguage(array $page): bool
    {
        $visibility = new PageTranslationVisibility((int)($page['l18n_cfg'] ?? 0));
        if ($this->language->getLanguageId() === 0) {
            return !$visibility->shouldBeHiddenInDefaultLanguage();
        }
        if (isset($page['_LOCALIZED_UID'])) {
            return true;
        }
        return $this->language->getFallbackType() !== 'strict' && !$visibility->shouldHideTranslationIfNoTranslatedRecordExists();
    }

    /**
     * @param list<array> $nodes
     */
    private function renderMenu(array $nodes): string
    {
        $out = '';
        $leaves = [];
        foreach ($nodes as $node) {
            if ($node['children'] === []) {
                $leaves[] = $node;
                continue;
            }
            $out .= '## ' . $node['title'] . "\n\n" . $this->renderList([$node], 0) . "\n";
        }
        if ($leaves !== []) {
            $label = $this->languageServiceFactory->createFromSiteLanguage($this->language)->sL(self::LLL . 'section.morePages') ?: 'More pages';
            $out .= '## ' . $label . "\n\n" . $this->renderList($leaves, 0) . "\n";
        }
        return $out;
    }

    /**
     * @param list<array> $optional
     */
    private function renderOptional(array $optional): string
    {
        return $optional === [] ? '' : "## Optional\n\n" . $this->renderList($optional, 0) . "\n";
    }

    /**
     * @param list<array> $nodes
     */
    private function renderList(array $nodes, int $depth): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if (isset($this->renderedUrls[$node['url']])) {
                $out .= $this->renderList($node['children'], $depth);
                continue;
            }
            $this->renderedUrls[$node['url']] = true;
            $out .= str_repeat('  ', $depth) . '- [' . str_replace(['[', ']'], ['\\[', '\\]'], $node['title']) . '](' . $node['url'] . ')'
                . ($node['note'] !== '' ? ': ' . $node['note'] : '') . "\n";
            $out .= $this->renderList($node['children'], $depth + 1);
        }
        return $out;
    }

    private function note(array $page): string
    {
        $note = $this->oneLine(strip_tags((string)($page['description'] ?? '')));
        if ($note === '') {
            $note = $this->oneLine(strip_tags((string)($page['abstract'] ?? '')));
        }
        if (mb_strlen($note) <= self::NOTE_LENGTH) {
            return $note;
        }
        $cut = mb_substr($note, 0, self::NOTE_LENGTH);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space !== false && $space > self::NOTE_LENGTH / 2 ? mb_substr($cut, 0, $space) : $cut, " ,;:.-") . '…';
    }

    private function oneLine(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function addTag(int $pageUid): void
    {
        if ($pageUid > 0) {
            $this->tags['pageId_' . $pageUid] = 'pageId_' . $pageUid;
        }
    }
}
