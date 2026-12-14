<?php

namespace Spatie\Crawler\UrlParsers;

use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use Spatie\Crawler\Enums\ResourceType;
use Spatie\Crawler\ExtractedUrl;
use Symfony\Component\DomCrawler\Crawler as DomCrawler;

class SitemapUrlParser implements UrlParser
{
    /** @return array<int, ExtractedUrl> */
    public function extractUrls(string $html, string $baseUrl): array
    {
        $domCrawler = new DomCrawler($html, $baseUrl);

        $urls = [];
        $seen = [];

        $locXPath = '//*[local-name()="url" or local-name()="sitemap"]/*[local-name()="loc"]';

        $domCrawler->filterXPath($locXPath)->each(function (DomCrawler $node) use (&$urls, &$seen) {
            $url = trim($node->text());

            if (! $url) {
                return;
            }

            $parsed = parse_url($url);

            if (! isset($parsed['scheme']) || ! in_array($parsed['scheme'], ['http', 'https'])) {
                return;
            }

            if (isset($seen[$url])) {
                return;
            }

            $seen[$url] = true;

            try {
                new Uri($url);
            } catch (InvalidArgumentException $exception) {
                $urls[] = new ExtractedUrl(url: $url, resourceType: ResourceType::Link, malformedReason: $exception->getMessage());

                return;
            }

            $urls[] = new ExtractedUrl(url: $url, resourceType: ResourceType::Link);
        });

        return $urls;
    }
}
