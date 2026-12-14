<?php

namespace Spatie\Crawler\Concerns;

use Spatie\Crawler\CrawlQueues\CrawlQueue;
use Spatie\Crawler\CrawlUrl;

trait HasCrawlQueue
{
    protected CrawlQueue $crawlQueue;

    public function crawlQueue(CrawlQueue $crawlQueue): self
    {
        $this->crawlQueue = $crawlQueue;

        return $this;
    }

    public function getCrawlQueue(): CrawlQueue
    {
        return $this->crawlQueue;
    }

    public function addToCrawlQueue(CrawlUrl $crawlUrl): self
    {
        if (strlen($crawlUrl->url) > $this->maximumUrlLength) {
            return $this;
        }

        $url = $this->normalizeUrlForCrawling($crawlUrl->url);

        // The pending URLs already fill the total crawl limit, so this URL would never be crawled
        $totalCrawlLimit = $this->getTotalCrawlLimit();
        if (! is_null($totalCrawlLimit) && $this->getTotalCrawlCount() + $this->crawlQueue->getPendingUrlCount() >= $totalCrawlLimit) {
            return $this;
        }

        if ($this->getCrawlQueue()->has($crawlUrl->url)) {
            return $this;
        }

        if ($this->matchesAlwaysCrawl($url)) {
            $this->crawlQueue->add($crawlUrl);

            return $this;
        }

        if ($this->matchesNeverCrawl($url)) {
            return $this;
        }

        // The crawled site decides how long this check takes, so once the crawl has to stop
        // it is left to getCrawlRequests(), which checks the limits before every url.
        $mustStop = $this->isInterrupted() || $this->reachedTimeLimits();

        if (! $mustStop && ! $this->isAllowedByRobotsTxt($url)) {
            return $this;
        }

        if (! $this->getCrawlProfile()->shouldCrawl($url)) {
            return $this;
        }

        $this->crawlQueue->add($crawlUrl);

        return $this;
    }
}
