<?php

namespace Spatie\Crawler\CrawlProfiles;

class CrawlSubdomains implements CrawlProfile
{
    protected string $baseHost;

    public function __construct(string $baseUrl)
    {
        $this->baseHost = strtolower(parse_url($baseUrl, PHP_URL_HOST) ?? $baseUrl);
    }

    public function shouldCrawl(string $url): bool
    {
        return $this->isSubdomainOfHost($url);
    }

    public function isSubdomainOfHost(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host)) {
            return false;
        }

        $host = strtolower($host);

        return $host === $this->baseHost || str_ends_with($host, ".{$this->baseHost}");
    }
}
