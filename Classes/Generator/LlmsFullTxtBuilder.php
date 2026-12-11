<?php

declare(strict_types=1);

namespace Taketool\Llms\Generator;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Taketool\Llms\Converter\HtmlToMarkdown;
use Taketool\Llms\Storage\FullTextStorage;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

final class LlmsFullTxtBuilder implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public const MAX_BYTES = 10000000;
    public const PAGE_CACHE_LIFETIME = 86400;
    public const PAGE_CACHE_TAG = 'llms_page';
    private const FETCH_TIMEOUT = 30;
    private const USER_AGENT = 'TYPO3 llms-full.txt generator (taketool/llms)';

    public function __construct(
        private readonly LlmsTxtBuilder $indexBuilder,
        private readonly HtmlToMarkdown $htmlToMarkdown,
        private readonly RequestFactory $requestFactory,
        private readonly CacheManager $cacheManager,
        private readonly FullTextStorage $storage,
    ) {}

    /**
     * @return array{pages: int, fetched: int, cached: int, failed: int, empty: int, bytes: int, truncated: bool}
     */
    public function build(Site $site, SiteLanguage $language, bool $force = false): array
    {
        $index = $this->indexBuilder->collectIndex($site, $language);
        $entries = $this->flatten($index['menu'], []);
        $cache = $this->cacheManager->getCache('pages');
        $stats = ['pages' => count($entries), 'fetched' => 0, 'cached' => 0, 'failed' => 0, 'empty' => 0, 'bytes' => 0, 'truncated' => false];

        $content = $index['header'];
        foreach ($entries as $entry) {
            $cacheIdentifier = 'llms_page_' . md5($entry['url']);
            $markdown = $force ? false : $cache->get($cacheIdentifier);
            if (is_string($markdown)) {
                $stats['cached']++;
            } else {
                $markdown = $this->fetch($entry['url']);
                if ($markdown === null) {
                    $stats['failed']++;
                    continue;
                }
                $stats['fetched']++;
                $tags = [self::PAGE_CACHE_TAG, 'pageId_' . $entry['uid']];
                if ($entry['targetUid'] > 0) {
                    $tags[] = 'pageId_' . $entry['targetUid'];
                }
                $cache->set($cacheIdentifier, $markdown, array_values(array_unique($tags)), self::PAGE_CACHE_LIFETIME);
            }
            if ($markdown === '') {
                $stats['empty']++;
                continue;
            }
            $section = '## ' . $entry['title'] . "\n\n"
                . 'Source: ' . $entry['url'] . "\n"
                . ($entry['path'] !== [] ? 'Path: ' . implode(' > ', $entry['path']) . "\n" : '')
                . "\n" . $markdown . "\n\n";
            if (strlen($content) + strlen($section) > self::MAX_BYTES) {
                $stats['truncated'] = true;
                $this->logger?->notice('llms-full.txt of site "{site}" reached {max} bytes, remaining pages left out', [
                    'site' => $site->getIdentifier(),
                    'max' => self::MAX_BYTES,
                ]);
                break;
            }
            $content .= $section;
        }

        $content = rtrim($content) . "\n";
        $isNew = !$this->storage->exists($site, $language);
        $this->storage->write($site, $language, $content);
        if ($isNew) {
            $cache->flushByTag('llms_txt_' . md5($site->getIdentifier()));
        }
        $stats['bytes'] = strlen($content);
        return $stats;
    }

    /**
     * @param list<array> $nodes
     * @param list<string> $path
     * @return list<array{uid: int, targetUid: int, title: string, url: string, path: list<string>}>
     */
    private function flatten(array $nodes, array $path, array &$seen = []): array
    {
        $entries = [];
        foreach ($nodes as $node) {
            if (!$node['external'] && !isset($seen[$node['url']])) {
                $seen[$node['url']] = true;
                $entries[] = [
                    'uid' => $node['uid'],
                    'targetUid' => $node['targetUid'],
                    'title' => $node['title'],
                    'url' => $node['url'],
                    'path' => $path,
                ];
            }
            array_push($entries, ...$this->flatten($node['children'], [...$path, $node['title']], $seen));
        }
        return $entries;
    }

    private function fetch(string $url): ?string
    {
        try {
            $response = $this->requestFactory->request($url, 'GET', [
                'timeout' => self::FETCH_TIMEOUT,
                'http_errors' => false,
                'allow_redirects' => true,
                'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'text/html'],
            ]);
        } catch (\Throwable $e) {
            $this->logger?->warning('llms-full.txt: {url} cannot be fetched: {message}', ['url' => $url, 'message' => $e->getMessage()]);
            return null;
        }
        if ($response->getStatusCode() !== 200) {
            $this->logger?->warning('llms-full.txt: {url} returned HTTP {status}', ['url' => $url, 'status' => $response->getStatusCode()]);
            return null;
        }
        $base = new Uri($url);
        return $this->htmlToMarkdown->convertDocument(
            (string)$response->getBody(),
            static function (string $href) use ($base): ?string {
                if ($href === '' || str_starts_with($href, '#') || preg_match('#^(javascript|data):#i', $href)) {
                    return null;
                }
                if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
                    return $href;
                }
                try {
                    return (string)UriResolver::resolve($base, new Uri($href));
                } catch (\Throwable) {
                    return null;
                }
            },
            1
        );
    }
}
