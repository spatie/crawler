<?php

use Spatie\Crawler\CrawledUrl;
use Spatie\Crawler\Crawler;

it('can collect urls', function () {
    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="/about">About</a><a href="/contact">Contact</a></body></html>',
            'https://example.com/about' => '<html><body>About</body></html>',
            'https://example.com/contact' => '<html><body>Contact</body></html>',
        ])
        ->ignoreRobots()
        ->foundUrls();

    expect($urls)->toHaveCount(3);
    expect($urls[0])->toBeInstanceOf(CrawledUrl::class);
});

it('collected urls contain status codes', function () {
    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="/missing">Missing</a></body></html>',
        ])
        ->ignoreRobots()
        ->foundUrls();

    $home = findUrl($urls, 'https://example.com/');
    expect($home)->not->toBeNull();
    expect($home->status)->toBe(200);
});

it('collected urls contain found on url', function () {
    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="/about">About</a></body></html>',
            'https://example.com/about' => '<html><body>About</body></html>',
        ])
        ->ignoreRobots()
        ->foundUrls();

    $about = findUrl($urls, 'https://example.com/about');
    expect($about)->not->toBeNull();
    expect($about->foundOnUrl)->toBe('https://example.com/');
});

it('collected urls contain depth', function () {
    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="/level1">L1</a></body></html>',
            'https://example.com/level1' => '<html><body><a href="/level2">L2</a></body></html>',
            'https://example.com/level2' => '<html><body>Deep</body></html>',
        ])
        ->ignoreRobots()
        ->foundUrls();

    $home = findUrl($urls, 'https://example.com/');
    expect($home->depth)->toBe(0);

    $level1 = findUrl($urls, 'https://example.com/level1');
    expect($level1->depth)->toBe(1);

    $level2 = findUrl($urls, 'https://example.com/level2');
    expect($level2->depth)->toBe(2);
});

it('foundUrls is additive with observers', function () {
    $crawledFromClosure = [];

    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body>Hello</body></html>',
        ])
        ->ignoreRobots()
        ->onCrawled(function (string $url) use (&$crawledFromClosure) {
            $crawledFromClosure[] = $url;
        })
        ->foundUrls();

    expect($urls)->toHaveCount(1);
    expect($crawledFromClosure)->toContain('https://example.com/');
});

it('can collect urls with internalOnly', function () {
    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="/page">Page</a><a href="https://other.com">Other</a></body></html>',
            'https://example.com/page' => '<html><body>Page</body></html>',
            'https://other.com' => '<html><body>Other</body></html>',
        ])
        ->ignoreRobots()
        ->internalOnly()
        ->foundUrls();

    $collectedUrls = array_map(fn (CrawledUrl $url) => $url->url, $urls);
    expect($collectedUrls)->toContain('https://example.com/');
    expect($collectedUrls)->toContain('https://example.com/page');
    expect($collectedUrls)->not->toContain('https://other.com');
});

it('does not let a link with user info hide the same url without user info', function () {
    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="https://nobody:x@example.com/page">Comment</a><a href="/page">Page</a></body></html>',
            'https://example.com/page' => '<html><body><a href="/page/child">Child</a></body></html>',
            'https://example.com/page/child' => '<html><body>Child</body></html>',
        ])
        ->ignoreRobots()
        ->internalOnly()
        ->foundUrls();

    expect(findUrl($urls, 'https://example.com/page')?->status)->toBe(200);
    expect(findUrl($urls, 'https://example.com/page/child')?->status)->toBe(200);
});

it('crawls dot segment and trailing slash variants only once', function (string $firstHref, string $expectedUrl, string $expectedChild) {
    $urls = Crawler::create('https://example.com/start')
        ->fake([
            'https://example.com/start' => '<a href="'.$firstHref.'">First</a><a href="https://example.com/a/b/..">Parent</a><a href="/a">Plain</a><a href="/a/">Directory</a><a href="//example.com/a/.">Current</a>',
            $expectedUrl => '<a href="child">Child</a><a href="https://example.com/a/b/..">Parent</a><a href="/a">Plain</a><a href="/a/">Directory</a>',
            $expectedChild => 'Child',
        ])
        ->ignoreRobots()
        ->foundUrls();

    expect(array_map(fn (CrawledUrl $url) => $url->url, $urls))->toEqualCanonicalizing([
        'https://example.com/start',
        $expectedUrl,
        $expectedChild,
    ]);
    expect(findUrl($urls, $expectedUrl)?->status)->toBe(200);
    expect(findUrl($urls, $expectedChild)?->status)->toBe(200);
})->with([
    'dot segment first' => ['https://example.com/a/b/..', 'https://example.com/a/', 'https://example.com/a/child'],
    'plain path first' => ['/a', 'https://example.com/a', 'https://example.com/child'],
]);

function findUrl(array $urls, string $targetUrl): ?CrawledUrl
{
    foreach ($urls as $url) {
        if ($url->url === $targetUrl) {
            return $url;
        }
    }

    return null;
}

it('collects urls that failed', function () {
    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="/missing">Missing</a></body></html>',
        ])
        ->ignoreRobots()
        ->foundUrls();

    expect($urls)->toHaveCount(2);

    $missing = findUrl($urls, 'https://example.com/missing');
    expect($missing)->not->toBeNull();
    expect($missing->status)->toBe(404);
    expect($missing->foundOnUrl)->toBe('https://example.com/');
});

it('does not collect malformed urls', function () {
    $failed = [];

    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="https:///AfyaVzw">Invalid</a><a href="//:invalid">Invalid</a><a href="/valid">Valid</a></body></html>',
            'https://example.com/valid' => '<html><body><a href="https:///AfyaVzw">Invalid</a></body></html>',
        ])
        ->ignoreRobots()
        ->onFailed(function (string $url) use (&$failed) {
            $failed[] = $url;
        })
        ->foundUrls();

    $collectedUrls = array_map(fn (CrawledUrl $url) => $url->url, $urls);

    expect($collectedUrls)->toEqualCanonicalizing([
        'https://example.com/',
        'https://example.com/valid',
    ]);

    expect($failed)->toContain('https:///AfyaVzw');
    expect($failed)->toContain('//:invalid');
});
