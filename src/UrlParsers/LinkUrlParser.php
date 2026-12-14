<?php

namespace Spatie\Crawler\UrlParsers;

use DOMElement;
use DOMEntityReference;
use DOMText;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;
use Spatie\Crawler\DomCrawlerFactory;
use Spatie\Crawler\Enums\ResourceType;
use Spatie\Crawler\ExtractedUrl;
use Symfony\Component\DomCrawler\Crawler as DomCrawler;
use Symfony\Component\DomCrawler\Link;

class LinkUrlParser implements UrlParser
{
    // Every relative link repeats the base URL, so the URLs of a page can take far more memory than the page itself
    protected const MAX_URL_BYTES_PER_PAGE = 1024 * 1024 * 8;

    protected int $remainingUrlBytes = self::MAX_URL_BYTES_PER_PAGE;

    protected ?string $contentType = null;

    /** @param array<int, ResourceType> $resourceTypes */
    public function __construct(
        protected bool $rejectNofollowLinks = true,
        protected array $resourceTypes = [ResourceType::Link],
    ) {}

    /**
     * A copy of this parser for a response with the given `Content-Type` header.
     * Its charset decodes HTML, before the charset that a real `<meta>` element
     * declares, and an XML media type is parsed as XML.
     */
    public function withContentType(?string $contentType): static
    {
        $parser = clone $this;
        $parser->contentType = $contentType;

        return $parser;
    }

    /** @return array<int, ExtractedUrl> */
    public function extractUrls(string $html, string $baseUrl): array
    {
        $domCrawler = DomCrawlerFactory::create(
            $html,
            $baseUrl,
            DomCrawlerFactory::charsetFromContentType($this->contentType ?? ''),
            DomCrawlerFactory::isXmlContentType($this->contentType ?? ''),
        );

        $resourceBaseUrl = $this->resolveBaseHref($domCrawler, $baseUrl);

        $urls = [];
        $seen = [];

        $this->remainingUrlBytes = self::MAX_URL_BYTES_PER_PAGE;

        // PHP's hash of a string array key is predictable, so a page can list URLs
        // that all get the same hash, and every lookup then compares all of them.
        // Hashing the key with a random seed first keeps lookups at constant time.
        $seed = random_int(PHP_INT_MIN, PHP_INT_MAX);

        foreach ($this->resourceTypes as $resourceType) {
            $extracted = match ($resourceType) {
                ResourceType::Link => $this->extractLinks($domCrawler, $baseUrl),
                ResourceType::Image => $this->extractImages($domCrawler, $resourceBaseUrl),
                ResourceType::Script => $this->extractScripts($domCrawler, $resourceBaseUrl),
                ResourceType::Stylesheet => $this->extractStylesheets($domCrawler, $resourceBaseUrl),
                ResourceType::OpenGraphImage => $this->extractOpenGraphImages($domCrawler, $resourceBaseUrl),
            };

            foreach ($extracted as $extractedUrl) {
                $key = hash('xxh128', $extractedUrl->url.'|'.$extractedUrl->resourceType->value, options: ['seed' => $seed]);

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $urls[] = $extractedUrl;
            }
        }

        return $urls;
    }

    /** @return array<int, ExtractedUrl> */
    protected function extractLinks(DomCrawler $domCrawler, string $baseUrl): array
    {
        $urls = [];

        // A single step instead of a union: libxml merges and sorts the node sets
        // of a union in quadratic time
        $links = $domCrawler->filterXpath('//*[self::a or self::link[@rel="next" or @rel="prev" or @hreflang]]')->links();

        foreach ($links as $link) {
            $urls[] = $this->processLink($link, $baseUrl);
        }

        return array_filter($urls);
    }

    /** @return array<int, ExtractedUrl> */
    protected function extractImages(DomCrawler $domCrawler, string $baseUrl): array
    {
        $urls = [];

        $domCrawler->filterXpath('//img[@src or @data-src]')->each(function (DomCrawler $node) use ($baseUrl, &$urls) {
            $src = $node->attr('src') ?: $node->attr('data-src');

            if ($src) {
                $extractedUrl = $this->resolveAndCreateExtractedUrl($src, $baseUrl, ResourceType::Image);

                if ($extractedUrl !== null) {
                    $urls[] = $extractedUrl;
                }
            }
        });

        return $urls;
    }

    /** @return array<int, ExtractedUrl> */
    protected function extractScripts(DomCrawler $domCrawler, string $baseUrl): array
    {
        $urls = [];

        $domCrawler->filterXpath('//*[self::script[@src] or self::link[@rel="modulepreload"]]')->each(function (DomCrawler $node) use ($baseUrl, &$urls) {
            $src = $node->attr('src') ?: $node->attr('href');

            if ($src) {
                $extractedUrl = $this->resolveAndCreateExtractedUrl($src, $baseUrl, ResourceType::Script);

                if ($extractedUrl !== null) {
                    $urls[] = $extractedUrl;
                }
            }
        });

        return $urls;
    }

    /** @return array<int, ExtractedUrl> */
    protected function extractStylesheets(DomCrawler $domCrawler, string $baseUrl): array
    {
        $urls = [];

        $domCrawler->filterXpath('//link[@rel="stylesheet" or @type="text/css" or @as="style"]')->each(function (DomCrawler $node) use ($baseUrl, &$urls) {
            $href = $node->attr('href');

            if ($href) {
                $extractedUrl = $this->resolveAndCreateExtractedUrl($href, $baseUrl, ResourceType::Stylesheet);

                if ($extractedUrl !== null) {
                    $urls[] = $extractedUrl;
                }
            }
        });

        return $urls;
    }

    /** @return array<int, ExtractedUrl> */
    protected function extractOpenGraphImages(DomCrawler $domCrawler, string $baseUrl): array
    {
        $urls = [];

        // The property is compared here and not in the XPath expression: DomCrawler takes
        // "og:" and "twitter:" for namespace prefixes and looks them up on every element,
        // which takes very long on an XML page with many namespace declarations.
        $domCrawler->filterXpath('//meta[@property]')->each(function (DomCrawler $node) use ($baseUrl, &$urls) {
            if (! in_array($node->attr('property'), ['og:image', 'twitter:image'], true)) {
                return;
            }

            $content = $node->attr('content');

            if ($content) {
                $extractedUrl = $this->resolveAndCreateExtractedUrl($content, $baseUrl, ResourceType::OpenGraphImage);

                if ($extractedUrl !== null) {
                    $urls[] = $extractedUrl;
                }
            }
        });

        return $urls;
    }

    protected function processLink(Link $link, string $baseUrl): ?ExtractedUrl
    {
        if ($this->isInvalidHrefNode($link)) {
            return null;
        }

        if ($this->rejectNofollowLinks && str_contains($link->getNode()->getAttribute('rel'), 'nofollow')) {
            return null;
        }

        if ($this->remainingUrlBytes <= 0) {
            return null;
        }

        try {
            $uri = $link->getUri();
        } catch (InvalidArgumentException $exception) {
            return new ExtractedUrl(
                url: $link->getNode()->getAttribute('href'),
                linkText: $this->extractLinkText($link->getNode()),
                resourceType: ResourceType::Link,
                malformedReason: $exception->getMessage(),
            );
        }

        $this->remainingUrlBytes -= strlen($uri);

        if (preg_match('/[\x00-\x1f\x7f]/', $uri)) {
            return new ExtractedUrl(
                url: $link->getNode()->getAttribute('href'),
                linkText: $this->extractLinkText($link->getNode()),
                resourceType: ResourceType::Link,
                malformedReason: 'URL contains control characters',
            );
        }

        $uri = $this->removeDotSegments($uri);

        $parsed = parse_url($uri);

        if ($parsed === false) {
            return new ExtractedUrl(
                url: $link->getNode()->getAttribute('href'),
                linkText: $this->extractLinkText($link->getNode()),
                resourceType: ResourceType::Link,
                malformedReason: "Unable to parse URL: {$uri}",
            );
        }

        if (! isset($parsed['scheme']) || ! in_array($parsed['scheme'], ['http', 'https'])) {
            return null;
        }

        if (str_contains($parsed['path'] ?? '', '/tel:')) {
            return null;
        }

        // Strip fragment
        $uri = explode('#', $uri, 2)[0];

        $linkText = $this->extractLinkText($link->getNode());

        try {
            new Uri($uri);
        } catch (InvalidArgumentException $exception) {
            return new ExtractedUrl(
                url: $link->getNode()->getAttribute('href'),
                linkText: $linkText,
                resourceType: ResourceType::Link,
                malformedReason: $exception->getMessage(),
            );
        }

        return new ExtractedUrl(
            url: $uri,
            linkText: $linkText,
            resourceType: ResourceType::Link,
        );
    }

    /**
     * Limit link text to prevent excessive memory usage from large DOM nodes.
     *
     * The text of a nested link belongs to that link only. Otherwise every
     * link around it would keep its own copy of the same text.
     */
    protected function extractLinkText(DOMElement $linkNode): ?string
    {
        $linkText = '';
        $depth = 0;
        $node = $linkNode->firstChild;

        while ($node !== null && strlen($linkText) < 4000) {
            if ($node instanceof DOMText || $node instanceof DOMEntityReference) {
                $linkText .= $node->textContent;
            }

            $isNestedLink = in_array($node->nodeName, ['a', 'link'], true);

            if ($node instanceof DOMElement && ! $isNestedLink && $node->firstChild !== null) {
                $node = $node->firstChild;
                $depth++;

                continue;
            }

            while ($node->nextSibling === null && $depth > 0) {
                $node = $node->parentNode;
                $depth--;
            }

            $node = $node->nextSibling;
        }

        return mb_strcut($linkText, 0, 4000, 'UTF-8') ?: null;
    }

    protected function resolveAndCreateExtractedUrl(string $src, string $baseUrl, ResourceType $resourceType): ?ExtractedUrl
    {
        if ($this->remainingUrlBytes <= 0) {
            return null;
        }

        try {
            $resolved = (string) UriResolver::resolve(new Uri($baseUrl), new Uri($src));
        } catch (InvalidArgumentException $exception) {
            return new ExtractedUrl(
                url: $src,
                resourceType: $resourceType,
                malformedReason: $exception->getMessage(),
            );
        }

        $this->remainingUrlBytes -= strlen($resolved);

        if (preg_match('/[\x00-\x1f\x7f]/', $resolved)) {
            return new ExtractedUrl(
                url: $src,
                resourceType: $resourceType,
                malformedReason: 'URL contains control characters',
            );
        }

        $parsed = parse_url($resolved);

        if (! isset($parsed['scheme']) || ! in_array($parsed['scheme'], ['http', 'https'])) {
            return null;
        }

        // Strip fragment
        $resolved = explode('#', $resolved, 2)[0];

        return new ExtractedUrl(
            url: $resolved,
            resourceType: $resourceType,
        );
    }

    protected function isInvalidHrefNode(Link $link): bool
    {
        if ($link->getNode()->nodeName !== 'a') {
            return false;
        }

        if ($link->getNode()->nextSibling !== null) {
            return false;
        }

        if ($link->getNode()->childNodes->length !== 0) {
            return false;
        }

        return true;
    }

    protected function removeDotSegments(string $uri): string
    {
        $parsed = parse_url($uri);

        if (! isset($parsed['path']) || ! str_contains($parsed['path'], '.')) {
            return $uri;
        }

        $path = $parsed['path'];
        $output = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($output);

                continue;
            }

            $output[] = $segment;
        }

        $normalizedPath = implode('/', $output);

        if ($normalizedPath !== '' && $normalizedPath[0] !== '/' && ($path[0] ?? '') === '/') {
            $normalizedPath = '/'.$normalizedPath;
        }

        $result = ($parsed['scheme'] ?? '').'://';

        if (isset($parsed['user'])) {
            $result .= $parsed['user'];
            if (isset($parsed['pass'])) {
                $result .= ':'.$parsed['pass'];
            }
            $result .= '@';
        }

        $result .= $parsed['host'] ?? '';

        if (isset($parsed['port'])) {
            $result .= ':'.$parsed['port'];
        }

        $result .= $normalizedPath;

        if (isset($parsed['query'])) {
            $result .= '?'.$parsed['query'];
        }

        if (isset($parsed['fragment'])) {
            $result .= '#'.$parsed['fragment'];
        }

        return $result;
    }

    protected function resolveBaseHref(DomCrawler $domCrawler, string $baseUrl): string
    {
        $baseHrefNodes = $domCrawler->filterXpath('//base[@href]');

        if ($baseHrefNodes->count() === 0) {
            return $baseUrl;
        }

        $baseHref = $baseHrefNodes->first()->attr('href');

        if (! $baseHref) {
            return $baseUrl;
        }

        try {
            return (string) UriResolver::resolve(new Uri($baseUrl), new Uri($baseHref));
        } catch (InvalidArgumentException) {
            return $baseUrl;
        }
    }
}
