<?php

use Spatie\Crawler\CrawledUrl;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\CrawlObservers\CrawlObserver;
use Spatie\Crawler\CrawlProgress;
use Spatie\Crawler\CrawlResponse;
use GuzzleHttp\Exception\RequestException;
use Spatie\Crawler\Enums\FinishReason;
use Spatie\Crawler\UrlParsers\LinkUrlParser;

it('closes response body streams after processing', function () {
    $responses = [];

    $observer = new class($responses) extends CrawlObserver
    {
        public function __construct(protected array &$responses) {}

        public function crawled(
            string $url,
            CrawlResponse $response,
            CrawlProgress $progress,
        ): void {
            $this->responses[] = $response->toPsrResponse();
        }
    };

    Crawler::create('https://example.com')
        ->addObserver($observer)
        ->fake([
            'https://example.com' => '<a href="/page1">Page 1</a><a href="/page2">Page 2</a>',
            'https://example.com/page1' => 'Page 1 content',
            'https://example.com/page2' => 'Page 2 content',
        ])
        ->start();

    expect($responses)->toHaveCount(3);

    foreach ($responses as $response) {
        expect($response->getBody()->isReadable())->toBeFalse();
    }
});

it('does not take over user info from links', function () {
    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<a href="https://nobody:x@example.com/page">Comment</a><a href="https://other@example.com/page">Comment</a><a href="/page">Page</a>',
            'https://example.com/page' => '<a href="/page/child">Child</a>',
            'https://example.com/page/child' => 'Child content',
        ])
        ->foundUrls();

    expect(array_map(fn (CrawledUrl $url) => $url->url, $urls))->toBe([
        'https://example.com/',
        'https://example.com/page',
        'https://example.com/page/child',
    ]);
});

it('keeps the user info of the page a link was found on', function () {
    $urls = Crawler::create('https://user:secret@example.com')
        ->fake([
            'https://user:secret@example.com' => '<a href="/page">Page</a><a href="https://user:secret@example.com/other">Other</a>',
            'https://user:secret@example.com/page' => 'Page content',
            'https://user:secret@example.com/other' => 'Other content',
        ])
        ->foundUrls();

    expect(array_map(fn (CrawledUrl $url) => [$url->url, $url->status], $urls))->toBe([
        ['https://user:secret@example.com/', 200],
        ['https://user:secret@example.com/page', 200],
        ['https://user:secret@example.com/other', 200],
    ]);
});

it('only fails the url of a page that the url parser cannot handle', function () {
    $urlParser = new class extends LinkUrlParser
    {
        public function extractUrls(string $html, string $baseUrl): array
        {
            if (str_contains($html, 'unparseable')) {
                throw new TypeError('Could not parse the page');
            }

            return parent::extractUrls($html, $baseUrl);
        }
    };

    $crawled = [];
    $failed = [];
    $progress = null;

    $finishReason = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<a href="/broken">Broken</a><a href="/valid">Valid</a>',
            'https://example.com/broken' => 'An unparseable page',
            'https://example.com/valid' => 'Valid page',
        ])
        ->urlParser($urlParser)
        ->concurrency(1)
        ->onCrawled(function (string $url, CrawlResponse $response, CrawlProgress $crawlProgress) use (&$crawled, &$progress) {
            $crawled[] = $url;
            $progress = $crawlProgress;
        })
        ->onFailed(function (string $url, RequestException $exception) use (&$failed) {
            $failed[$url] = $exception;
        })
        ->start();

    expect($finishReason)->toBe(FinishReason::Completed);
    expect($crawled)->toBe(['https://example.com/', 'https://example.com/valid']);
    expect(array_keys($failed))->toBe(['https://example.com/broken']);
    expect($failed['https://example.com/broken']->getMessage())->toBe('Could not parse the page');
    expect($failed['https://example.com/broken']->getPrevious())->toBeInstanceOf(TypeError::class);
    expect($progress->urlsCrawled)->toBe(2);
    expect($progress->urlsFailed)->toBe(1);
});
