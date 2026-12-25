<?php

namespace Spatie\Crawler\UrlParsers;

use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use Spatie\Crawler\Enums\ResourceType;
use Spatie\Crawler\ExtractedUrl;
use Spatie\Crawler\SafeDomCrawler;
use Symfony\Component\DomCrawler\Crawler as DomCrawler;

class SitemapUrlParser implements UrlParser
{
    /** @return array<int, ExtractedUrl> */
    public function extractUrls(string $html, string $baseUrl): array
    {
        // A sitemap is always XML. Left to detect the type itself, DomCrawler parses
        // everything that does not start with "<?xml" as HTML, which has no CDATA
        // sections and would turn the text inside them into elements.
        $domCrawler = new SafeDomCrawler(null, $baseUrl);
        $domCrawler->addXmlContent(ltrim($html, "\xEF\xBB\xBF \t\r\n"));

        // A broken sitemap is not XML at all. The HTML parser recovers what it can,
        // and a sitemap with correctly escaped CDATA never ends up here.
        if ($domCrawler->count() === 0 && ! $domCrawler->refusedXml) {
            $domCrawler = new SafeDomCrawler($html, $baseUrl);
        }

        $urls = [];
        $seen = [];

        // PHP's hash of a string array key is predictable, so a sitemap can list URLs
        // that all get the same hash, and every lookup then compares all of them.
        // Hashing the key with a random seed first keeps lookups at constant time.
        $seed = random_int(PHP_INT_MIN, PHP_INT_MAX);

        // A single step, so that libxml finds the elements in document order. It has to
        // sort the result of `url/loc` when `<url>` elements are nested, in quadratic time.
        // A valid `loc` only contains text. Nested (e.g. unclosed) `loc` elements would
        // each yield the text of all their descendants, so those are skipped.
        $locXPath = '//*[local-name()="loc" and not(*)][parent::*[local-name()="url" or local-name()="sitemap"]]';

        $domCrawler->filterXPath($locXPath)->each(function (DomCrawler $node) use (&$urls, &$seen, $seed) {
            $url = trim($node->text());

            if (! $url) {
                return;
            }

            $parsed = parse_url($url);

            if (! isset($parsed['scheme']) || ! in_array(strtolower($parsed['scheme']), ['http', 'https'])) {
                return;
            }

            $key = hash('xxh128', $url, options: ['seed' => $seed]);

            if (isset($seen[$key])) {
                return;
            }

            $seen[$key] = true;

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
