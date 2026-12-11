<?php

declare(strict_types=1);

namespace Taketool\Llms\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Taketool\Llms\Generator\LlmsTxtBuilder;
use Taketool\Llms\Storage\FullTextStorage;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

#[Autoconfigure(public: true)]
final class LlmsTxtMiddleware implements MiddlewareInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    private const FILE_NAME = 'llms.txt';
    private const CACHE_LIFETIME = 86400;
    private const BROWSER_MAX_AGE = 3600;

    public function __construct(
        private readonly LlmsTxtBuilder $builder,
        private readonly CacheManager $cacheManager,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly FullTextStorage $fullTextStorage,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $site = $request->getAttribute('site');
        $language = $request->getAttribute('language');
        if (!$site instanceof Site
            || !$language instanceof SiteLanguage
            || !in_array($request->getMethod(), ['GET', 'HEAD'], true)
            || !(bool)$site->getSettings()->get('llms.enable', false)
        ) {
            return $handler->handle($request);
        }
        $basePath = rtrim($language->getBase()->getPath(), '/') . '/';
        $content = match ($request->getUri()->getPath()) {
            $basePath . self::FILE_NAME => $this->llmsTxt($site, $language),
            $basePath . FullTextStorage::FILE_NAME => (bool)$site->getSettings()->get('llms.full.enable', false)
                ? $this->fullTextStorage->read($site, $language)
                : null,
            default => null,
        };
        if ($content === null) {
            return $handler->handle($request);
        }

        $etag = '"' . md5($content) . '"';
        $response = $this->responseFactory->createResponse()
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'public, max-age=' . self::BROWSER_MAX_AGE)
            ->withHeader('ETag', $etag)
            ->withHeader('X-Robots-Tag', 'noindex');
        $clientEtags = array_map(
            static fn(string $tag): string => preg_replace('#^W/#', '', trim($tag)) ?? '',
            explode(',', $request->getHeaderLine('If-None-Match'))
        );
        if (in_array($etag, $clientEtags, true)) {
            return $response->withStatus(304);
        }
        if ($request->getMethod() === 'HEAD') {
            return $response->withHeader('Content-Length', (string)strlen($content));
        }
        return $response->withBody($this->streamFactory->createStream($content));
    }

    private function llmsTxt(Site $site, SiteLanguage $language): ?string
    {
        $cache = $this->cacheManager->getCache('pages');
        $siteTag = 'llms_txt_' . md5($site->getIdentifier());
        $cacheIdentifier = $siteTag . '_' . $language->getLanguageId();
        $content = $cache->get($cacheIdentifier);
        if (is_string($content)) {
            return $content;
        }
        try {
            $result = $this->builder->build($site, $language);
        } catch (\Throwable $e) {
            $this->logger?->error('llms.txt for site "{site}" could not be built: {message}', [
                'site' => $site->getIdentifier(),
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
            return null;
        }
        $cache->set($cacheIdentifier, $result['content'], ['llms_txt', $siteTag, ...$result['tags']], self::CACHE_LIFETIME);
        return $result['content'];
    }
}
