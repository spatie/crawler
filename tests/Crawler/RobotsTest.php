<?php

use GuzzleHttp\Middleware;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\CrawlProfiles\CrawlInternalUrls;
use Spatie\Crawler\Test\TestClasses\Log;

beforeEach(function () {
    Log::reset();
});

it('should not follow robots txt disallowed links', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->start();

    expect(['url' => 'https://example.com/txt-disallow', 'foundOn' => 'https://example.com/'])
        ->notToBeCrawled();
});

it('does not allow a root ignored url', function () {
    createCrawler('https://example.com/txt-disallow')
        ->fake(fullSiteFakes())
        ->start();

    expect(['url' => 'https://example.com/txt-disallow', 'foundOn' => 'https://example.com/'])
        ->notToBeCrawled();
});

it('should follow robots txt disallowed links when robots are ignored', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->ignoreRobots()
        ->start();

    expect(['url' => 'https://example.com/txt-disallow', 'foundOn' => 'https://example.com/'])
        ->toBeCrawledOnce();
});

it('should follow robots meta follow links', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->start();

    expect(['url' => 'https://example.com/meta-nofollow', 'foundOn' => 'https://example.com/meta-follow'])
        ->toBeCrawledOnce();
});

it('should follow robots meta nofollow links when robots are ignored', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->ignoreRobots()
        ->start();

    expect(['url' => 'https://example.com/meta-nofollow-target', 'foundOn' => 'https://example.com/meta-nofollow'])
        ->toBeCrawledOnce();
});

it('should not index robots meta noindex', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->start();

    expect(['url' => 'https://example.com/meta-nofollow', 'foundOn' => 'https://example.com/meta-follow'])
        ->toBeCrawledOnce();

    expect(['url' => 'https://example.com/meta-follow'])
        ->notToBeCrawled();
});

it('should index robots meta noindex when robots are ignored', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->ignoreRobots()
        ->start();

    expect(['url' => 'https://example.com/meta-follow', 'foundOn' => 'https://example.com/'])
        ->toBeCrawledOnce();
});

it('should not follow robots header disallowed links', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->start();

    expect(['url' => 'https://example.com/header-disallow', 'foundOn' => 'https://example.com/'])
        ->notToBeCrawled();
});

it('should follow robots header disallowed links when robots are ignored', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->ignoreRobots()
        ->start();

    expect(['url' => 'https://example.com/header-disallow', 'foundOn' => 'https://example.com/'])
        ->toBeCrawledOnce();
});

it('should check depth when respecting robots', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->respectRobots()
        ->depth(1)
        ->start();

    expect(['url' => 'https://example.com/link3', 'foundOn' => 'https://example.com/link2'])
        ->notToBeCrawled();
});

it('should not return RobotsTxt instance when not respecting robots', function () {
    $crawler = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->ignoreRobots();
    $crawler->start();

    expect($crawler->getRobotsTxt())
        ->toBe(null);
});

it('should check depth when ignoring robots', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->ignoreRobots()
        ->depth(1)
        ->start();

    expect(['url' => 'https://example.com/link3', 'foundOn' => 'https://example.com/link2'])
        ->notToBeCrawled();
});

it('should respect custom user agent rules', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->respectRobots()
        ->depth(1)
        ->userAgent('my-agent')
        ->start();

    expect([
        ['url' => 'https://example.com/txt-disallow-custom-user-agent', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/txt-disallow', 'foundOn' => 'https://example.com/'],
    ])->each->notToBeCrawled();

    expect(['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/'])
        ->toBeCrawledOnce();
});

it('does not request robots txt when the start url is outside the crawl scope', function (Closure $restrictScope) {
    $requested = [];

    $trackRequests = Middleware::mapRequest(function ($request) use (&$requested) {
        $requested[] = (string) $request->getUri();

        return $request;
    });

    $crawler = Crawler::create('https://other.com')
        ->fake([
            'https://other.com/robots.txt' => "User-agent: *\nDisallow:",
            'https://other.com' => '<html><body>Other</body></html>',
        ])
        ->respectRobots()
        ->middleware($trackRequests, 'track-requests');

    $restrictScope($crawler);

    $crawler->start();

    expect($requested)->toBe([]);
    expect($crawler->getRobotsTxt())->toBe(null);
})->with([
    'shouldCrawl' => [fn (Crawler $crawler) => $crawler->shouldCrawl(fn (string $url) => parse_url($url, PHP_URL_HOST) === 'example.com')],
    'crawlProfile' => [fn (Crawler $crawler) => $crawler->crawlProfile(new CrawlInternalUrls('https://example.com'))],
    'neverCrawl' => [fn (Crawler $crawler) => $crawler->neverCrawl(['https://other.com/*'])],
]);

it('requests robots txt when the start url is inside the crawl scope', function (Closure $restrictScope) {
    $requested = [];

    $trackRequests = Middleware::mapRequest(function ($request) use (&$requested) {
        $requested[] = (string) $request->getUri();

        return $request;
    });

    $crawler = Crawler::create('https://example.com')
        ->fake([
            'https://example.com/robots.txt' => "User-agent: *\nDisallow: /blocked",
            'https://example.com' => '<html><body>Home</body></html>',
        ])
        ->respectRobots()
        ->middleware($trackRequests, 'track-requests');

    $restrictScope($crawler);

    $crawler->start();

    expect($requested)->toBe(['https://example.com/robots.txt', 'https://example.com/']);
    expect($crawler->getRobotsTxt())->not->toBe(null);
})->with([
    'shouldCrawl' => [fn (Crawler $crawler) => $crawler->shouldCrawl(fn (string $url) => parse_url($url, PHP_URL_HOST) === 'example.com')],
    'alwaysCrawl' => [fn (Crawler $crawler) => $crawler->shouldCrawl(fn (string $url) => false)->alwaysCrawl(['https://example.com/*'])],
]);

it('ignores robots txt rules beyond the first 500 KiB', function () {
    $robotsTxt = "User-agent: *\nDisallow: /early\n";
    $robotsTxt .= str_repeat("# padding\n", 1024 * 50);
    $robotsTxt .= "Disallow: /late\n";

    createCrawler()
        ->fake([
            'https://example.com/robots.txt' => $robotsTxt,
            'https://example.com' => '<a href="/early">Early</a><a href="/late">Late</a>',
            'https://example.com/early' => 'Early',
            'https://example.com/late' => 'Late',
        ])
        ->start();

    expect(['url' => 'https://example.com/early', 'foundOn' => 'https://example.com/'])
        ->notToBeCrawled();

    expect(['url' => 'https://example.com/late', 'foundOn' => 'https://example.com/'])
        ->toBeCrawledOnce();
});

it('ignores a robots txt rule that is cut off at 500 KiB', function () {
    $robotsTxt = "User-agent: *\nDisallow: /early\n";
    $robotsTxt .= str_repeat('#', 1024 * 500 - strlen($robotsTxt) - strlen("\nDisallow: /"));
    $robotsTxt .= "\nDisallow: /late\n";

    createCrawler()
        ->fake([
            'https://example.com/robots.txt' => $robotsTxt,
            'https://example.com' => '<a href="/early">Early</a><a href="/link">Link</a>',
            'https://example.com/early' => 'Early',
            'https://example.com/link' => 'Link',
        ])
        ->start();

    expect(['url' => 'https://example.com/early', 'foundOn' => 'https://example.com/'])
        ->notToBeCrawled();

    expect(['url' => 'https://example.com/link', 'foundOn' => 'https://example.com/'])
        ->toBeCrawledOnce();
});
