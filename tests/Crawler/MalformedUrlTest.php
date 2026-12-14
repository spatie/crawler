<?php

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\RedirectMiddleware;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\CrawlProgress;
use Spatie\Crawler\CrawlResponse;
use Spatie\Crawler\Enums\FinishReason;
use Spatie\Crawler\ExtractedUrl;
use Spatie\Crawler\UrlParsers\UrlParser;

it('reports malformed urls via crawlFailed', function () {
    $failed = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => 'There is an <a href="https:///AfyaVzw">invalid</a> url and a <a href="/valid">valid</a> link',
            'https://example.com/valid' => 'Valid page',
        ])
        ->ignoreRobots()
        ->onCrawled(function () {})
        ->onFailed(function (string $url, RequestException $exception, CrawlProgress $progress) use (&$failed) {
            $failed[] = ['url' => $url, 'message' => $exception->getMessage()];
        })
        ->start();

    $failedUrls = array_column($failed, 'url');

    expect($failedUrls)->toContain('https:///AfyaVzw');

    $malformed = array_values(array_filter($failed, fn ($item) => $item['url'] === 'https:///AfyaVzw'))[0] ?? null;
    expect($malformed['message'])->toContain('Malformed URL');
});

it('still crawls valid urls when malformed urls are present', function () {
    $crawled = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => 'There is an <a href="https:///AfyaVzw">invalid</a> url and a <a href="/valid">valid</a> link',
            'https://example.com/valid' => 'Valid page',
        ])
        ->ignoreRobots()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toContain('https://example.com/');
    expect($crawled)->toContain('https://example.com/valid');
});

it('reports urls that cannot be turned into a request via crawlFailed and keeps crawling', function (string $href) {
    $crawled = [];
    $failed = [];

    $finishReason = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => 'There is an <a href="'.$href.'">invalid</a> url and a <a href="/valid">valid</a> link',
            'https://example.com/valid' => 'Valid page',
        ])
        ->ignoreRobots()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->onFailed(function (string $url, RequestException $exception, CrawlProgress $progress) use (&$failed) {
            $failed[$url] = $exception->getMessage();
        })
        ->start();

    expect($finishReason)->toBe(FinishReason::Completed);
    expect($crawled)->toContain('https://example.com/valid');
    expect($failed)->toHaveKey($href);
    expect($failed[$href])->toContain('Malformed URL');
})->with([
    'port with a sign' => 'https://example.com:+80/',
    'bracketed userinfo' => 'https://[::1]@example.com/page',
    'space in the host' => 'https://exa mple.com/',
]);

it('still crawls a page when a url that cannot be turned into a request has the same normalized url', function () {
    $crawled = [];
    $failed = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => 'There is an <a href="https://example.com:+443/valid">invalid</a> url and a <a href="/valid">valid</a> link',
            'https://example.com/valid' => 'Valid page',
        ])
        ->ignoreRobots()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->onFailed(function (string $url) use (&$failed) {
            $failed[] = $url;
        })
        ->start();

    expect($crawled)->toContain('https://example.com/valid');
    expect($failed)->toBe(['https://example.com:+443/valid']);
});

it('reports queued urls that cannot be turned into a request via crawlFailed and keeps crawling', function () {
    $customParser = new class implements UrlParser
    {
        public function extractUrls(string $html, string $baseUrl): array
        {
            return [
                new ExtractedUrl(url: 'https://example.com:+443/invalid', linkText: 'Invalid'),
                new ExtractedUrl(url: 'https://example.com/valid'),
            ];
        }
    };

    $willCrawl = [];
    $crawled = [];
    $failed = [];

    $crawler = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => 'Home page',
            'https://example.com/valid' => 'Valid page',
        ])
        ->ignoreRobots()
        ->urlParser($customParser)
        ->onWillCrawl(function (string $url) use (&$willCrawl) {
            $willCrawl[] = $url;
        })
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->onFailed(function (string $url, RequestException $exception, CrawlProgress $progress, ?string $foundOnUrl, ?string $linkText) use (&$failed) {
            $failed[] = [$url, $exception->getMessage(), $progress->urlsFailed, $foundOnUrl, $linkText];
        });

    expect($crawler->start())->toBe(FinishReason::Completed);
    expect($willCrawl)->toBe(['https://example.com/', 'https://example.com/valid']);
    expect($crawled)->toBe(['https://example.com/', 'https://example.com/valid']);
    expect($failed)->toBe([[
        'https://example.com:+443/invalid',
        'Malformed URL `https://example.com:+443/invalid`: Unable to parse URI: https://example.com:+443/invalid',
        1,
        'https://example.com/',
        'Invalid',
    ]]);
    expect($crawler->getTotalCrawlCount())->toBe(2);
    expect($crawler->getCrawlProgress()->urlsPending)->toBe(0);
});

it('reports a start url that cannot be turned into a request via crawlFailed', function () {
    $failed = [];

    $finishReason = Crawler::create('https://exa mple.com/')
        ->fake([])
        ->ignoreRobots()
        ->onFailed(function (string $url, RequestException $exception) use (&$failed) {
            $failed[$url] = $exception->getMessage();
        })
        ->start();

    expect($finishReason)->toBe(FinishReason::Completed);
    expect($failed)->toHaveKey('https://exa mple.com/');
    expect($failed['https://exa mple.com/'])->toContain('Malformed URL');
});

it('reports malformed urls via crawlFailed when the redirect history is not a valid url', function () {
    $crawled = [];
    $failed = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => CrawlResponse::fake(
                'There is an <a href="https:///AfyaVzw">invalid</a> url',
                headers: ['Content-Type' => 'text/html', RedirectMiddleware::HISTORY_HEADER => 'https://example.com:+80/'],
            ),
        ])
        ->ignoreRobots()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->onFailed(function (string $url, RequestException $exception, CrawlProgress $progress) use (&$failed) {
            $failed[$url] = $exception->getMessage();
        })
        ->start();

    expect($crawled)->toBe(['https://example.com/']);
    expect($failed)->toHaveKey('https:///AfyaVzw');
    expect($failed['https:///AfyaVzw'])->toContain('Malformed URL');
});
