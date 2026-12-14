<?php

use Spatie\Crawler\CrawlQueues\ArrayCrawlQueue;
use Spatie\Crawler\CrawlUrl;

beforeEach(function () {
    $this->crawlQueue = new ArrayCrawlQueue;
});

test('a url can be added to crawl queue', function () {
    $crawlUrl = new CrawlUrl('https://example.com');

    $this->crawlQueue->add($crawlUrl);

    expect($this->crawlQueue->getPendingUrl())
        ->toBe($crawlUrl);
});

it('can determine if there are pending urls', function () {
    expect($this->crawlQueue->hasPendingUrls())
        ->toBeFalse();

    $this
        ->crawlQueue
        ->add(new CrawlUrl('https://example.com'));

    expect($this->crawlQueue->hasPendingUrls())
        ->toBeTrue();
});

it('can get an url at the specified index', function () {
    $url1 = new CrawlUrl('https://example1.com/');
    $url2 = new CrawlUrl('https://example2.com/');

    $this->crawlQueue->add($url1);
    $this->crawlQueue->add($url2);

    $urlInCrawlQueue = $this->crawlQueue->getUrlById($url1->id)->url;

    expect($urlInCrawlQueue)
        ->toBe('https://example1.com/');

    $urlInCrawlQueue = $this->crawlQueue->getUrlById($url2->id)->url;

    expect($urlInCrawlQueue)
        ->toBe('https://example2.com/');
});

it('can determine if has a given url', function () {
    expect($this->crawlQueue->has('https://example1.com/'))
        ->toBeFalse();

    $crawlUrl = new CrawlUrl('https://example1.com/');
    $this->crawlQueue->add($crawlUrl);

    expect($this->crawlQueue->has('https://example1.com/'))
        ->toBeTrue();
});

it('can mark a url as processed', function () {
    $crawlUrl = new CrawlUrl('https://example1.com/');

    expect($this->crawlQueue->hasAlreadyBeenProcessed($crawlUrl))
        ->toBeFalse();

    $this->crawlQueue->add($crawlUrl);

    expect($this->crawlQueue->hasAlreadyBeenProcessed($crawlUrl))
        ->toBeFalse();

    $this->crawlQueue->markAsProcessed($crawlUrl);

    expect($this->crawlQueue->hasAlreadyBeenProcessed($crawlUrl))
        ->toBeTrue();
});

it('can remove all processed urls from the pending urls', function () {
    $crawlUrl1 = new CrawlUrl('https://example1.com/');
    $crawlUrl2 = new CrawlUrl('https://example2.com/');

    $this->crawlQueue
        ->add($crawlUrl1)
        ->add($crawlUrl2);

    $this->crawlQueue->markAsProcessed($crawlUrl1);

    $pendingUrlCount = 0;

    while ($url = $this->crawlQueue->getPendingUrl()) {
        $pendingUrlCount++;
        $this->crawlQueue->markAsProcessed($url);
    }

    expect($pendingUrlCount)->toBe(1);
});

it('uses the normalized url as id', function () {
    $crawlUrl = new CrawlUrl('https://Example.com:443/page/');

    $this->crawlQueue->add($crawlUrl);

    expect($crawlUrl->id)->toBe('https://example.com/page');
    expect($this->crawlQueue->getUrlById($crawlUrl->id))->toBe($crawlUrl);
});

it('can be continued after it was serialized', function () {
    $this->crawlQueue
        ->add(new CrawlUrl('https://example.com/processed'))
        ->add(new CrawlUrl('https://example.com/pending'));

    $this->crawlQueue->markAsProcessed(new CrawlUrl('https://example.com/processed'));

    $crawlQueue = unserialize(serialize($this->crawlQueue));

    expect($crawlQueue->has('https://example.com/processed'))->toBeTrue();
    expect($crawlQueue->hasAlreadyBeenProcessed(new CrawlUrl('https://example.com/processed')))->toBeTrue();
    expect($crawlQueue->getUrlById('https://example.com/pending')->url)->toBe('https://example.com/pending');

    $crawlQueue->add(new CrawlUrl('https://example.com/pending'));
    $crawlQueue->markAsProcessed($crawlQueue->getPendingUrl());

    expect($crawlQueue->getUrlCount())->toBe(2);
    expect($crawlQueue->hasPendingUrls())->toBeFalse();
});

it('can be continued after it was serialized with the normalized urls as keys', function () {
    $processed = new CrawlUrl('https://example.com/processed', id: 'https://example.com/processed');
    $pending = new CrawlUrl('https://example.com/pending', id: 'https://example.com/pending');

    // This is how earlier versions stored the urls
    (function () use ($processed, $pending) {
        $this->urls = [$processed->id => $processed, $pending->id => $pending];
        $this->pendingUrls = [$pending->id => $pending];
    })->call($this->crawlQueue);

    $crawlQueue = unserialize(serialize($this->crawlQueue));

    expect($crawlQueue->has('https://example.com/processed'))->toBeTrue();
    expect($crawlQueue->hasAlreadyBeenProcessed(new CrawlUrl('https://example.com/processed')))->toBeTrue();
    expect($crawlQueue->getUrlById('https://example.com/pending')->url)->toBe('https://example.com/pending');

    $crawlQueue->add(new CrawlUrl('https://example.com/pending'));
    $crawlQueue->markAsProcessed($crawlQueue->getPendingUrl());

    expect($crawlQueue->getUrlCount())->toBe(2);
    expect($crawlQueue->hasPendingUrls())->toBeFalse();
});

it('adds urls with colliding array key hashes as fast as other urls', function () {
    $addUrls = function (array $urls) {
        $crawlQueue = new ArrayCrawlQueue;
        $startedAt = microtime(true);

        foreach ($urls as $url) {
            if (! $crawlQueue->has($url)) {
                $crawlQueue->add(new CrawlUrl($url));
            }
        }

        return [$crawlQueue->getPendingUrlCount(), microtime(true) - $startedAt];
    };

    [$count, $seconds] = $addUrls(urlsWithArrayKeyHashes(20_000, colliding: false));
    [$collidingCount, $collidingSeconds] = $addUrls(urlsWithArrayKeyHashes(20_000, colliding: true));

    expect($count)->toBe(20_000);
    expect($collidingCount)->toBe(20_000);
    expect($collidingSeconds)->toBeLessThan($seconds * 10);
});
