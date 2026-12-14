<?php

namespace Spatie\Crawler\Concerns;

use Closure;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriNormalizer;
use InvalidArgumentException;
use Spatie\Crawler\CrawlProfiles\ClosureCrawlProfile;
use Spatie\Crawler\CrawlProfiles\CrawlAllUrls;
use Spatie\Crawler\CrawlProfiles\CrawlInternalUrls;
use Spatie\Crawler\CrawlProfiles\CrawlProfile;

trait HasCrawlScope
{
    /**
     * fnmatch() rejects strings longer than the platform's FILENAME_MAX with a
     * warning (4096 on Linux, 1024 on macOS/BSD). We use the lowest common
     * value so behavior is consistent across platforms; real URLs almost never
     * exceed this anyway.
     */
    protected int $fnmatchMaxLength = 1024;

    protected ?CrawlProfile $crawlProfile = null;

    protected ?string $scopeMode = null;

    protected bool $matchWww = false;

    protected bool $includeSubdomains = false;

    protected array $alwaysCrawlPatterns = [];

    protected array $neverCrawlPatterns = [];

    public function internalOnly(): self
    {
        $this->scopeMode = 'internal';
        $this->crawlProfile = null;

        return $this;
    }

    public function matchWww(): self
    {
        $this->matchWww = true;

        return $this;
    }

    public function includeSubdomains(): self
    {
        $this->includeSubdomains = true;

        if ($this->scopeMode === null) {
            $this->scopeMode = 'internal';
            $this->crawlProfile = null;
        }

        return $this;
    }

    public function shouldCrawl(Closure $closure): self
    {
        $this->crawlProfile = new ClosureCrawlProfile($closure);
        $this->scopeMode = null;

        return $this;
    }

    public function crawlProfile(CrawlProfile $crawlProfile): self
    {
        $this->crawlProfile = $crawlProfile;
        $this->scopeMode = null;

        return $this;
    }

    public function alwaysCrawl(array $patterns): self
    {
        $this->alwaysCrawlPatterns = array_merge($this->alwaysCrawlPatterns, $patterns);

        return $this;
    }

    public function neverCrawl(array $patterns): self
    {
        $this->neverCrawlPatterns = array_merge($this->neverCrawlPatterns, $patterns);

        return $this;
    }

    public function matchesAlwaysCrawl(string $url): bool
    {
        if (strlen($url) > $this->fnmatchMaxLength) {
            return false;
        }

        foreach ($this->alwaysCrawlPatterns as $pattern) {
            if (fnmatch($pattern, $url)) {
                return true;
            }
        }

        return false;
    }

    public function matchesNeverCrawl(string $url): bool
    {
        // A URL that is too long to be matched cannot be shown to fall outside
        // the patterns, so it is excluded rather than let through unchecked.
        if (strlen($url) > $this->fnmatchMaxLength) {
            return $this->neverCrawlPatterns !== [];
        }

        foreach ($this->neverCrawlPatterns as $pattern) {
            if (fnmatch($pattern, $url)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the always/never crawl patterns and the crawl profile allow the URL.
     * Checked before any request that does not go through the crawl queue, such as
     * the robots.txt fetch and redirects, so credentials never leave the scope.
     */
    public function isInCrawlScope(string $url): bool
    {
        $url = $this->normalizeUrlForCrawling($url);

        if ($this->matchesAlwaysCrawl($url)) {
            return true;
        }

        if ($this->matchesNeverCrawl($url)) {
            return false;
        }

        return $this->getCrawlProfile()->shouldCrawl($url);
    }

    /**
     * Patterns and profiles must judge the URL that is requested, not one of its
     * many spellings. PSR-7 and curl would otherwise lowercase the host, drop a
     * default port and so on after the checks, and the server decodes letters
     * that were percent-encoded, so `http://STATUS.example.com/%61dmin` would
     * get past a `neverCrawl()` pattern for `*://status.example.com/admin*`.
     */
    public function normalizeUrlForCrawling(string $url): string
    {
        try {
            $uri = new Uri($url);
        } catch (InvalidArgumentException) {
            // Reported as malformed when it is requested
            return $url;
        }

        // curl reads a decimal host, such as 2130706433, as an IPv4 address
        $host = $uri->getHost();
        if (preg_match('/^\d{1,10}$/', $host) && (int) $host <= 0xFFFFFFFF) {
            $uri = $uri->withHost(long2ip((int) $host));
        }

        $uri = UriNormalizer::normalize(
            $uri->withFragment('')->withUserInfo(''),
            UriNormalizer::CAPITALIZE_PERCENT_ENCODING
            | UriNormalizer::DECODE_UNRESERVED_CHARACTERS
            | UriNormalizer::CONVERT_EMPTY_PATH
            | UriNormalizer::REMOVE_DEFAULT_PORT
            | UriNormalizer::REMOVE_DOT_SEGMENTS,
        );

        return (string) $uri;
    }

    public function getCrawlProfile(): CrawlProfile
    {
        return $this->crawlProfile ?? new CrawlAllUrls;
    }

    protected function resolveScope(): void
    {
        if ($this->crawlProfile !== null) {
            return;
        }

        $this->crawlProfile = match ($this->scopeMode) {
            'internal' => new CrawlInternalUrls($this->baseUrl, $this->matchWww, $this->includeSubdomains),
            default => new CrawlAllUrls,
        };
    }
}
