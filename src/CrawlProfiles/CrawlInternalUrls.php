<?php

namespace Spatie\Crawler\CrawlProfiles;

class CrawlInternalUrls implements CrawlProfile
{
    protected string $baseHost;

    public function __construct(
        string $baseUrl,
        protected bool $matchWww = false,
        protected bool $includeSubdomains = false,
    ) {
        $host = parse_url($baseUrl, PHP_URL_HOST);

        $this->baseHost = strtolower(is_string($host) ? $host : $baseUrl);
    }

    public function shouldCrawl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        $host = is_string($host) ? strtolower($host) : null;

        if ($this->baseHost === $host) {
            return true;
        }

        if (! $this->matchWww && ! $this->includeSubdomains) {
            return false;
        }

        $strippedBase = $this->stripWww($this->baseHost);
        $strippedHost = $this->stripWww($host ?? '');

        if ($strippedBase === '') {
            return false;
        }

        if ($this->matchWww && $strippedBase === $strippedHost) {
            return true;
        }

        if ($this->includeSubdomains && str_ends_with($strippedHost, ".{$strippedBase}")) {
            return true;
        }

        return false;
    }

    protected function stripWww(string $host): string
    {
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
