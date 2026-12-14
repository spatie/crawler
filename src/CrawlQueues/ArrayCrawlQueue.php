<?php

namespace Spatie\Crawler\CrawlQueues;

use Spatie\Crawler\CrawlUrl;
use Spatie\Crawler\Exceptions\UrlNotFoundByIndex;

class ArrayCrawlQueue implements CrawlQueue, TracksExecutionTime
{
    /** @var CrawlUrl[] */
    protected array $urls = [];

    /** @var CrawlUrl[] */
    protected array $pendingUrls = [];

    protected int $executionTime = 0;

    protected ?int $seed = null;

    public function add(CrawlUrl $crawlUrl): CrawlQueue
    {
        $normalizedUrl = $this->normalizeUrl($crawlUrl->url);
        $key = $this->getKey($normalizedUrl);

        if (! isset($this->urls[$key])) {
            $crawlUrl->id = $normalizedUrl;

            $this->urls[$key] = $crawlUrl;
            $this->pendingUrls[$key] = $crawlUrl;
        }

        return $this;
    }

    public function hasPendingUrls(): bool
    {
        return (bool) $this->pendingUrls;
    }

    public function getUrlById(mixed $id): CrawlUrl
    {
        $key = $this->getKey((string) $id);

        if (! isset($this->urls[$key])) {
            throw new UrlNotFoundByIndex("Crawl url {$id} not found in collection.");
        }

        return $this->urls[$key];
    }

    public function hasAlreadyBeenProcessed(CrawlUrl $crawlUrl): bool
    {
        $key = $this->getKey($this->normalizeUrl($crawlUrl->url));

        if (isset($this->pendingUrls[$key])) {
            return false;
        }

        if (isset($this->urls[$key])) {
            return true;
        }

        return false;
    }

    public function markAsProcessed(CrawlUrl $crawlUrl): void
    {
        unset($this->pendingUrls[$this->getKey($this->normalizeUrl($crawlUrl->url))]);
    }

    public function getProcessedUrlCount(): int
    {
        return count($this->urls) - count($this->pendingUrls);
    }

    public function has(string $url): bool
    {
        return isset($this->urls[$this->getKey($this->normalizeUrl($url))]);
    }

    public function getPendingUrl(): ?CrawlUrl
    {
        foreach ($this->pendingUrls as $pendingUrl) {
            return $pendingUrl;
        }

        return null;
    }

    public function getUrlCount(): int
    {
        return count($this->urls);
    }

    public function getPendingUrlCount(): int
    {
        return count($this->pendingUrls);
    }

    public function getExecutionTime(): int
    {
        return $this->executionTime;
    }

    public function addExecutionTime(int $seconds): void
    {
        $this->executionTime += $seconds;
    }

    public function __wakeup(): void
    {
        if ($this->seed !== null) {
            return;
        }

        // A queue that was serialized before the keys were hashed has the normalized URLs as keys
        $hashKeys = fn (array $urls) => array_combine(
            array_map(fn (int|string $normalizedUrl) => $this->getKey((string) $normalizedUrl), array_keys($urls)),
            $urls,
        );

        $this->urls = $hashKeys($this->urls);
        $this->pendingUrls = $hashKeys($this->pendingUrls);
    }

    /**
     * PHP's hash of a string array key is predictable, so a site can list URLs that
     * all get the same hash, and every lookup then compares all of them. Hashing
     * the normalized URL with a random seed first keeps lookups at constant time.
     */
    protected function getKey(string $normalizedUrl): string
    {
        $this->seed ??= random_int(PHP_INT_MIN, PHP_INT_MAX);

        return hash('xxh128', $normalizedUrl, options: ['seed' => $this->seed]);
    }

    protected function normalizeUrl(string $url): string
    {
        $parsed = parse_url($url);

        if ($parsed === false || ! isset($parsed['host'])) {
            return $url;
        }

        $scheme = strtolower($parsed['scheme'] ?? 'https');
        $host = strtolower($parsed['host']);

        $port = $parsed['port'] ?? null;
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        $path = $parsed['path'] ?? '/';
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        $query = $parsed['query'] ?? null;
        if ($query === '') {
            $query = null;
        }

        $userInfo = $parsed['user'] ?? '';
        if (isset($parsed['pass'])) {
            $userInfo .= ':'.$parsed['pass'];
        }

        $normalized = $scheme.'://';

        if ($userInfo !== '') {
            $normalized .= $userInfo.'@';
        }

        $normalized .= $host;

        if ($port !== null) {
            $normalized .= ':'.$port;
        }

        $normalized .= $path;

        if ($query !== null) {
            $normalized .= '?'.$query;
        }

        return $normalized;
    }
}
