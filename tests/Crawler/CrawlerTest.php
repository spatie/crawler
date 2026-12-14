<?php

namespace Spatie\Crawler\Test;

use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\CrawlProfiles\CrawlInternalUrls;
use Spatie\Crawler\CrawlProfiles\CrawlProfile;
use Spatie\Crawler\CrawlProfiles\CrawlSubdomains;
use Spatie\Crawler\CrawlProgress;
use Spatie\Crawler\CrawlResponse;
use Spatie\Crawler\Enums\FinishReason;
use Spatie\Crawler\Enums\ResourceType;
use Spatie\Crawler\Exceptions\InvalidCrawlRequestHandler;
use Spatie\Crawler\ExtractedUrl;
use Spatie\Crawler\Test\TestClasses\CrawlLogger;
use Spatie\Crawler\Test\TestClasses\Log;
use Spatie\Crawler\UrlParsers\UrlParser;
use stdClass;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use RuntimeException;
use Spatie\Crawler\CrawlQueues\ArrayCrawlQueue;
use Spatie\Crawler\CrawlQueues\CrawlQueue;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\RedirectMiddleware;

beforeEach(function () {
    Log::reset();
});

it('will crawl all found urls', function () {
    $reason = createCrawler()
        ->fake(fullSiteFakes())
        ->start();

    expect(regularUrls())->each->toBeCrawledOnce();

    expect(javascriptInjectedUrls())->each->notToBeCrawled();

    expect($reason)->toBe(FinishReason::Completed);
});

it('will not crawl tel links', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->start();

    expect(['url' => 'https://example.com/tel:123', 'foundOn' => 'https://example.com/'])
        ->notToBeCrawled();
});

it('will handle multiple observers', function () {
    Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->addObserver(new CrawlLogger('Observer A'))
        ->addObserver(new CrawlLogger('Observer B'))
        ->start();

    expect(Log::getContents())
        ->toContain('Observer A')
        ->toContain('Observer B');
});

it('can add multiple observers at once with variadic addObserver', function () {
    Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->addObserver(new CrawlLogger('Observer A'), new CrawlLogger('Observer B'))
        ->start();

    expect(Log::getContents())
        ->toContain('Observer A')
        ->toContain('Observer B');
});

it('can crawl uris without scheme', function () {
    createCrawler('example.com')
        ->fake(fullSiteFakes())
        ->defaultScheme('https')
        ->start();

    expect(regularUrls())->each->toBeCrawledOnce();
});

it('uses a crawl profile to determine what should be crawled', function () {
    $crawlProfile = new class implements CrawlProfile
    {
        public function shouldCrawl(string $url): bool
        {
            return parse_url($url, PHP_URL_PATH) !== '/link3';
        }
    };

    createCrawler()
        ->fake(fullSiteFakes())
        ->crawlProfile($crawlProfile)
        ->start();

    expect([
        ['url' => 'https://example.com/'],
        ['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/link2', 'foundOn' => 'https://example.com/'],
    ])->each->toBeCrawledOnce();

    expect(['url' => 'https://example.com/link3'])->notToBeCrawled();
});

it('will pass the correct link texts', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->start();

    expect([
        ['url' => 'https://example.com/'],
        ['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/', 'linkText' => 'Link1'],
        ['url' => 'https://example.com/link2', 'foundOn' => 'https://example.com/', 'linkText' => 'Link2'],
    ])->each->toBeCrawledOnce();
});

it('will get the text from a html link', function () {
    createCrawler('https://example.com/link-with-html')
        ->fake(fullSiteFakes())
        ->start();

    expect([
        'url' => 'https://example.com/link1',
        'foundOn' => 'https://example.com/link-with-html',
        'linkText' => 'Link text inner',
    ])->toBeCrawledOnce();
});

it('uses crawl profile for internal urls', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->crawlProfile(new CrawlInternalUrls('https://example.com'))
        ->start();

    expect(['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/', 'linkText' => 'Link1'])
        ->toBeCrawledOnce();

    expect(['url' => 'https://external.example.org/'])
        ->notToBeCrawled();
});

it('matches www variant when matchWww is enabled', function () {
    $crawled = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="https://www.example.com/page">WWW page</a><a href="https://other.com">Other</a></body></html>',
            'https://www.example.com/page' => '<html><body>WWW page content</body></html>',
            'https://other.com' => '<html><body>Other site</body></html>',
        ])
        ->ignoreRobots()
        ->internalOnly()
        ->matchWww()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toContain('https://www.example.com/page');
    expect($crawled)->not->toContain('https://other.com');
});

it('does not match www variant by default', function () {
    $crawled = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="https://www.example.com/page">WWW page</a></body></html>',
            'https://www.example.com/page' => '<html><body>WWW page content</body></html>',
        ])
        ->ignoreRobots()
        ->internalOnly()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->not->toContain('https://www.example.com/page');
});

it('matches non-www from www base when matchWww is enabled', function () {
    $crawled = [];

    Crawler::create('https://www.example.com')
        ->fake([
            'https://www.example.com' => '<html><body><a href="https://example.com/page">Non-WWW page</a></body></html>',
            'https://example.com/page' => '<html><body>Page content</body></html>',
        ])
        ->ignoreRobots()
        ->internalOnly()
        ->matchWww()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toContain('https://example.com/page');
});

it('crawls subdomains when includeSubdomains is enabled with internalOnly', function () {
    $crawled = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="https://blog.example.com">Blog</a><a href="https://other.com">Other</a></body></html>',
            'https://blog.example.com' => '<html><body>Blog content</body></html>',
            'https://other.com' => '<html><body>Other site</body></html>',
        ])
        ->ignoreRobots()
        ->internalOnly()
        ->includeSubdomains()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toContain('https://blog.example.com');
    expect($crawled)->not->toContain('https://other.com');
});

it('does not crawl subdomains by default with internalOnly', function () {
    $crawled = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="https://blog.example.com">Blog</a></body></html>',
            'https://blog.example.com' => '<html><body>Blog content</body></html>',
        ])
        ->ignoreRobots()
        ->internalOnly()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->not->toContain('https://blog.example.com');
});

it('includeSubdomains strips www before subdomain check', function () {
    $crawled = [];

    Crawler::create('https://www.example.com')
        ->fake([
            'https://www.example.com' => '<html><body><a href="https://blog.example.com">Blog</a></body></html>',
            'https://blog.example.com' => '<html><body>Blog content</body></html>',
        ])
        ->ignoreRobots()
        ->internalOnly()
        ->includeSubdomains()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toContain('https://blog.example.com');
});

it('includeSubdomains works together with matchWww', function () {
    $crawled = [];

    Crawler::create('https://www.example.com')
        ->fake([
            'https://www.example.com' => '<html><body><a href="https://example.com/page">Main</a><a href="https://blog.example.com">Blog</a></body></html>',
            'https://example.com/page' => '<html><body>Main page</body></html>',
            'https://blog.example.com' => '<html><body>Blog content</body></html>',
        ])
        ->ignoreRobots()
        ->internalOnly()
        ->matchWww()
        ->includeSubdomains()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toContain('https://example.com/page');
    expect($crawled)->toContain('https://blog.example.com');
});

it('can handle pages with invalid urls', function () {
    $crawlProfile = new class implements CrawlProfile
    {
        public function shouldCrawl(string $url): bool
        {
            return true;
        }
    };

    createCrawler('https://example.com/invalid-url')
        ->fake(fullSiteFakes())
        ->crawlProfile($crawlProfile)
        ->start();

    expect(['url' => 'https://example.com/invalid-url'])
        ->toBeCrawledOnce();
});

it('respects the total crawl limit', function () {
    foreach (range(1, 8) as $maximumCrawlCount) {
        Log::reset();

        $reason = createCrawler()
            ->fake(fullSiteFakes())
            ->limit($maximumCrawlCount)
            ->ignoreRobots()
            ->crawlProfile(new CrawlInternalUrls('https://example.com'))
            ->start();

        expectCrawledUrlCount($maximumCrawlCount);
        expect($reason)->toBe(FinishReason::CrawlLimitReached);
    }
});

it('does not queue urls beyond the total crawl limit', function (array $alwaysCrawlPatterns) {
    $crawler = createCrawler()
        ->fake(fullSiteFakes())
        ->limit(3)
        ->ignoreRobots()
        ->crawlProfile(new CrawlInternalUrls('https://example.com'))
        ->alwaysCrawl($alwaysCrawlPatterns);

    expect($crawler->start())->toBe(FinishReason::CrawlLimitReached);

    expectCrawledUrlCount(3);
    expect($crawler->getCrawlProgress()->urlsFound)->toBe(3);
    expect($crawler->getCrawlProgress()->urlsPending)->toBe(0);
})->with([
    'urls accepted by the crawl profile' => [[]],
    'urls matching alwaysCrawl patterns' => [['*']],
]);

it('respects the current crawl limit', function () {
    foreach (range(1, 8) as $maximumCrawlCount) {
        Log::reset();

        createCrawler()
            ->fake(fullSiteFakes())
            ->limitPerExecution($maximumCrawlCount)
            ->ignoreRobots()
            ->crawlProfile(new CrawlInternalUrls('https://example.com'))
            ->start();

        expectCrawledUrlCount($maximumCrawlCount);
    }
});

it('respects current before total limit', function () {
    foreach (range(1, 8) as $maximumCrawlCount) {
        Log::reset();

        createCrawler()
            ->fake(fullSiteFakes())
            ->limitPerExecution(4)
            ->limit($maximumCrawlCount)
            ->ignoreRobots()
            ->crawlProfile(new CrawlInternalUrls('https://example.com'))
            ->start();

        expectCrawledUrlCount($maximumCrawlCount > 4 ? 4 : $maximumCrawlCount);
    }
});

it('resets limitPerExecution count between start calls', function () {
    $crawled = [];

    $crawler = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->limitPerExecution(2)
        ->ignoreRobots()
        ->crawlProfile(new CrawlInternalUrls('https://example.com'))
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        });

    $crawler->start();
    $firstRunCount = count($crawled);

    $crawler->start();
    $secondRunCount = count($crawled) - $firstRunCount;

    expect($firstRunCount)->toBe(2);
    expect($secondRunCount)->toBeGreaterThanOrEqual(1);
});

it('doesnt extract links if the crawled page exceeds the maximum response size', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->maxResponseSizeInBytes(10)
        ->start();

    expect(['url' => 'https://example.com/'])
        ->toBeCrawledOnce();

    expect([
        ['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/link2', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/dir/link4', 'foundOn' => 'https://example.com/'],
    ])->each->notToBeCrawled();
});

it('will crawl to specified depth', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->depth(1)
        ->start();

    expect([
        ['url' => 'https://example.com/'],
        ['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/link2', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/dir/link4', 'foundOn' => 'https://example.com/'],
    ])->each->toBeCrawledOnce();

    expect([
        ['url' => 'https://external.example.org/'],
        ['url' => 'https://example.com/link3'],
        ['url' => 'https://example.com/notExists'],
        ['url' => 'https://example.com/dir/link5'],
        ['url' => 'https://example.com/dir/subdir/link5'],
    ])->each->notToBeCrawled();

    Log::reset();

    createCrawler()
        ->fake(fullSiteFakes())
        ->depth(2)
        ->start();

    expect([
        ['url' => 'https://example.com/'],
        ['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/link2', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/dir/link4', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://external.example.org/', 'foundOn' => 'https://example.com/link1'],
        ['url' => 'https://example.com/link3', 'foundOn' => 'https://example.com/link2'],
        ['url' => 'https://example.com/dir/link5', 'foundOn' => 'https://example.com/dir/link4'],
    ])->each->toBeCrawledOnce();

    expect([
        ['url' => 'https://example.com/notExists'],
        ['url' => 'https://example.com/dir/link5'],
        ['url' => 'https://example.com/dir/subdir/link5'],
    ])->each->notToBeCrawled();
});

it('crawls every page within the specified depth when a shallower page responds late', function () {
    $pages = [
        'https://example.com/' => '<a href="/slow">Slow</a><a href="/fast">Fast</a>',
        'https://example.com/slow' => '<a href="/target">Target</a>',
        'https://example.com/fast' => '<a href="/fast/detour">Detour</a>',
        'https://example.com/fast/detour' => '<a href="/target">Target</a>',
        'https://example.com/target' => '<a href="/target/child">Child</a>',
        'https://example.com/target/child' => 'Three links away from the start URL',
    ];

    $requestsInFlight = [];

    // Responds to the requests in flight one at a time, and to /slow only
    // when it is the last one left.
    $handler = function (RequestInterface $request) use ($pages, &$requestsInFlight) {
        $url = (string) $request->getUri();

        return $requestsInFlight[$url] = new Promise(function () use ($pages, &$requestsInFlight, $url) {
            while (isset($requestsInFlight[$url])) {
                $fastUrls = array_diff(array_keys($requestsInFlight), ['https://example.com/slow']);
                $respondingUrl = reset($fastUrls) ?: 'https://example.com/slow';

                $promise = $requestsInFlight[$respondingUrl];
                unset($requestsInFlight[$respondingUrl]);

                $promise->resolve(new Response(200, ['Content-Type' => 'text/html'], $pages[$respondingUrl]));

                Utils::queue()->run();
            }
        });
    };

    $depths = [];

    Crawler::create('https://example.com', ['handler' => $handler])
        ->ignoreRobots()
        ->concurrency(2)
        ->depth(3)
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$depths) {
            $depths[$url] = $response->depth();
        })
        ->start();

    ksort($depths);

    expect($depths)->toBe([
        'https://example.com/' => 0,
        'https://example.com/fast' => 1,
        'https://example.com/fast/detour' => 2,
        'https://example.com/slow' => 1,
        'https://example.com/target' => 2,
        'https://example.com/target/child' => 3,
    ]);
});

test('profile crawls a domain and its subdomains', function () {
    $baseUrl = 'https://spatie.be';

    $urls = [
        'https://spatie.be' => true,
        'https://subdomain.spatie.be' => true,
        'https://www.subdomain.spatie.be' => true,
        'https://sub.dom.ain.spatie.be' => true,
        'https://subdomain.example.com' => false,
        'https://example.com' => false,
        'https://notspatie.be' => false,
        'https://malicious-spatie.be' => false,
    ];

    $profile = new CrawlSubdomains($baseUrl);

    foreach ($urls as $url => $bool) {
        expect($profile->isSubdomainOfHost($url))
            ->toBe($bool);
    }
});

test('profiles do not treat an unparsable or empty base url as an empty host', function (string $baseUrl) {
    $urls = [
        'http://intranet.corp./payroll',
        'http://example.com./',
        'http://www./',
        'mailto:someone@example.com',
    ];

    $profiles = [
        new CrawlSubdomains($baseUrl),
        new CrawlInternalUrls($baseUrl, matchWww: true, includeSubdomains: true),
    ];

    foreach ($profiles as $profile) {
        foreach ($urls as $url) {
            expect($profile->shouldCrawl($url))->toBeFalse();
        }
    }
})->with([
    'customer.test./page:99999',
    'customer.test.://',
    'http://',
    '',
]);

test('internal urls profile does not treat a bare www base host as an empty host', function () {
    $profile = new CrawlInternalUrls('http://www./', matchWww: true, includeSubdomains: true);

    expect($profile->shouldCrawl('http://www./'))->toBeTrue();
    expect($profile->shouldCrawl('http://intranet.corp./payroll'))->toBeFalse();
});

it('crawls subdomains', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->depth(2)
        ->crawlProfile(new CrawlSubdomains('https://example.com'))
        ->start();

    expect([
        ['url' => 'https://example.com/'],
        ['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/link2', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/dir/link4', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/link3', 'foundOn' => 'https://example.com/link2'],
        ['url' => 'https://example.com/dir/link5', 'foundOn' => 'https://example.com/dir/link4'],
        ['url' => 'https://sub.example.com/subdomainpage', 'foundOn' => 'https://example.com/link2'],
        ['url' => 'https://subdomain.sub.example.com/subdomainpage', 'foundOn' => 'https://example.com/link2'],
    ])->each->toBeCrawledOnce();

    expect([
        ['url' => 'https://example.com/notExists'],
        ['url' => 'https://example.com/dir/link5'],
        ['url' => 'https://example.com/dir/subdir/link5'],
        ['url' => 'https://external.example.org/', 'foundOn' => 'https://example.com/link1'],
    ])->each->notToBeCrawled();
});

it('extracts links from external pages when profile allows them', function () {
    $crawled = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><a href="https://external.com/page">External</a></html>',
            'https://external.com/page' => '<html><a href="https://external.com/deeper">Deeper</a></html>',
            'https://external.com/deeper' => '<html>Deeper page</html>',
        ])
        ->ignoreRobots()
        ->depth(3)
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toContain('https://example.com/');
    expect($crawled)->toContain('https://external.com/page');
    expect($crawled)->toContain('https://external.com/deeper');
});

it('extracts links from alwaysCrawl external pages', function () {
    $crawled = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><a href="https://cdn.example.com/asset">Asset</a></html>',
            'https://cdn.example.com/asset' => '<html><a href="https://cdn.example.com/sub">Sub</a></html>',
            'https://cdn.example.com/sub' => '<html>Sub page</html>',
        ])
        ->ignoreRobots()
        ->internalOnly()
        ->alwaysCrawl(['https://cdn.example.com/*'])
        ->depth(3)
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toContain('https://cdn.example.com/asset');
    expect($crawled)->toContain('https://cdn.example.com/sub');
});

it('should not follow nofollow links', function () {
    createCrawler()
        ->fake(fullSiteFakes())
        ->depth(1)
        ->start();

    expect(['url' => 'https://example.com/nofollow', 'foundOn' => 'https://example.com/'])
        ->notToBeCrawled();
});

it('should handle redirects correctly when tracking is active', function () {
    $fakes = fullSiteFakes();
    $fakes['https://example.com/dir1/internal-redirect-entry/'] = '<a href="../loop-generator/internal-redirect/trapped/">trapped</a> <a href="../../dir1/internal-redirect/trap/">trap-start</a>';
    $fakes['https://example.com/dir1/internal-redirect/trap/'] = CrawlResponse::fake('', 301, ['Location' => 'https://example.com/dir1/internal-redirect-entry/']);
    $fakes['https://example.com/dir1/loop-generator/internal-redirect/trapped/'] = 'It should be crawled once';

    createCrawler('https://example.com/dir1/internal-redirect-entry/')
        ->fake($fakes)
        ->start();

    expectCrawledUrlCount(3);
});

it('exposes redirect history on crawl response', function () {
    $redirectHistories = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><a href="/old-page">Link</a></html>',
            'https://example.com/old-page' => CrawlResponse::fake('', 301, ['Location' => 'https://example.com/new-page']),
            'https://example.com/new-page' => '<html>New page</html>',
        ])
        ->ignoreRobots()
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$redirectHistories) {
            $redirectHistories[$url] = [
                'wasRedirected' => $response->wasRedirected(),
                'history' => $response->redirectHistory(),
            ];
        })
        ->start();

    expect($redirectHistories['https://example.com/']['wasRedirected'])->toBeFalse();
    expect($redirectHistories['https://example.com/']['history'])->toBe([]);
});

it('should handle redirects correctly when max depth is specified', function () {
    $fakes = fullSiteFakes();
    $fakes['https://example.com/redirect-home/'] = CrawlResponse::fake('', 301, ['Location' => 'https://example.com/']);

    createCrawler('https://example.com/redirect-home/')
        ->fake($fakes)
        ->depth(5)
        ->start();

    expect(['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/'])->toBeCrawledOnce();
});

it('respects the requested delay between requests', function () {
    $start = time();

    createCrawler()
        ->fake(fullSiteFakes())
        ->depth(2)
        ->delay(500) // 500ms
        ->crawlProfile(new CrawlSubdomains('https://example.com'))
        ->start();

    $end = time();

    $diff = $end - $start;

    // At 500ms delay per URL, crawling multiple URLs should take several seconds.
    expect($diff)->toBeGreaterThan(4);
});

test('custom crawl request handlers must extend abstracts', function () {
    Crawler::create('https://example.com')->fulfilledHandler(stdClass::class);

    Crawler::create('https://example.com')->failedHandler(stdClass::class);
})->throws(InvalidCrawlRequestHandler::class);

it('will only crawl correct mime types when asked to', function () {
    createCrawler('https://example.com/content-types')
        ->fake(contentTypeFakes())
        ->allowedMimeTypes(['text/html', 'text/plain'])
        ->start();

    expect([
        ['url' => 'https://example.com/content-types/music.mp3', 'foundOn' => 'https://example.com/content-types'],
        ['url' => 'https://example.com/content-types/video.mkv', 'foundOn' => 'https://example.com/content-types'],
    ])->each->toBeCrawledOnce();

    expect(['url' => 'https://example.com/content-types/normal.html', 'foundOn' => 'https://example.com/content-types'])
        ->toBeCrawledOnce();

    // Non-parseable responses are reported to observers but links are not extracted from them
    expect([
        ['url' => 'https://example.com/content-types/music.html', 'foundOn' => 'https://example.com/content-types/music.mp3'],
        ['url' => 'https://example.com/content-types/video.html', 'foundOn' => 'https://example.com/content-types/video.mkv'],
    ])->each->notToBeCrawled();

    expectCrawledUrlCount(4);
});

it('reports filtered mime types to observers with empty body', function () {
    $crawled = [];

    Crawler::create('https://example.com/content-types')
        ->fake(contentTypeFakes())
        ->allowedMimeTypes(['text/html'])
        ->ignoreRobots()
        ->onCrawled(function (string $url, CrawlResponse $response, CrawlProgress $progress) use (&$crawled) {
            $crawled[$url] = $response->body();
        })
        ->start();

    expect($crawled)->toHaveKey('https://example.com/content-types/music.mp3');
    expect($crawled)->toHaveKey('https://example.com/content-types/video.mkv');
    expect($crawled)->toHaveKey('https://example.com/content-types/normal.html');

    expect($crawled['https://example.com/content-types/music.mp3'])->toBe('');
    expect($crawled['https://example.com/content-types/video.mkv'])->toBe('');
    expect($crawled['https://example.com/content-types/normal.html'])->not->toBe('');
});

it('will crawl all content types when not explicitly whitelisted', function () {
    createCrawler('https://example.com/content-types')
        ->fake(contentTypeFakes())
        ->start();

    expect([
        ['url' => 'https://example.com/content-types/music.html', 'foundOn' => 'https://example.com/content-types/music.mp3'],
        ['url' => 'https://example.com/content-types/video.html', 'foundOn' => 'https://example.com/content-types/video.mkv'],
    ])->each->toBeCrawledOnce();

    expectCrawledUrlCount(6);
});

it('will allow streaming responses when the client asks for it', function () {
    createCrawler('https://example.com/content-types', ['stream' => true])
        ->fake(contentTypeFakes())
        ->start();

    expect([
        ['url' => 'https://example.com/content-types/music.html', 'foundOn' => 'https://example.com/content-types/music.mp3'],
        ['url' => 'https://example.com/content-types/video.html', 'foundOn' => 'https://example.com/content-types/video.mkv'],
    ])->each->toBeCrawledOnce();

    expectCrawledUrlCount(6);
});

it('will not crawl half parsed href tags', function () {
    createCrawler('https://example.com/incomplete-href')
        ->fake(fullSiteFakes())
        ->start();

    expect(['url' => 'https://example.com/invalid-link', 'foundOn' => 'https://example.com/incomplete-href'])
        ->notToBeCrawled();

    expectCrawledUrlCount(3);
});

it('respects the total execution time limit', function () {
    $crawler = createCrawler()
        ->fake(fullSiteFakes())
        ->depth(2)
        ->delay(500) // 500ms
        ->timeLimit(2)
        ->crawlProfile(new CrawlSubdomains('https://example.com'));

    $reason = $crawler->start();

    // At 500ms delay per URL, only four URLs can be crawled in 2 seconds.
    expectCrawledUrlCount(4);
    expect($reason)->toBe(FinishReason::TimeLimitReached);

    $reason = $crawler->start();

    expectCrawledUrlCount(4);
    expect($reason)->toBe(FinishReason::TimeLimitReached);
});

it('respects the current execution time limit', function () {
    $crawler = createCrawler()
        ->fake(fullSiteFakes())
        ->depth(2)
        ->delay(500) // 500ms
        ->timeLimitPerExecution(2)
        ->crawlProfile(new CrawlSubdomains('https://example.com'));

    $crawler->start();

    // At 500ms delay per URL, only four URLs can be crawled in 2 seconds.
    expectCrawledUrlCount(4);

    $crawler->start();

    expectCrawledUrlCount(11);
});

it('leaves the robots txt check to the next execution once the time limit is reached', function () {
    $crawler = createCrawler()
        ->fake(fullSiteFakes())
        ->timeLimitPerExecution(1)
        ->onCrawled(function (string $url) {
            if ($url === 'https://example.com/') {
                sleep(1); // the time limit is reached before the links of the page are queued
            }
        });

    $reason = $crawler->start();

    expect($reason)->toBe(FinishReason::TimeLimitReached);
    expectCrawledUrlCount(1);
    expect($crawler->getCrawlQueue()->has('https://example.com/txt-disallow'))->toBeTrue();
    expect($crawler->getCrawlQueue()->has('https://example.com/link1'))->toBeTrue();

    $reason = $crawler->timeLimitPerExecution(60)->start();

    expect($reason)->toBe(FinishReason::Completed);
    expect(regularUrls())->each->toBeCrawledOnce();
    expect(['url' => 'https://example.com/txt-disallow', 'foundOn' => 'https://example.com/'])
        ->notToBeCrawled();
});

it('should return the user agent', function () {
    $crawler = Crawler::create('https://example.com')
        ->userAgent('test/1.2.3');

    expect($crawler->getUserAgent())
        ->toBe('test/1.2.3');
});

it('should return default user agent when none is set', function () {
    expect(Crawler::create('https://example.com')->getUserAgent())
        ->not->toBeEmpty();
});

it('should change the default base url scheme to https', function () {
    $crawler = Crawler::create('https://example.com')
        ->defaultScheme('https');

    expect($crawler->getDefaultScheme())
        ->toEqual('https');
});

it('accepts a custom url parser', function () {
    $customParser = new class implements UrlParser
    {
        public function extractUrls(string $html, string $baseUrl): array
        {
            return [
                new ExtractedUrl(
                    url: 'https://example.com/custom-parsed',
                    linkText: 'Custom',
                    resourceType: ResourceType::Link,
                ),
            ];
        }
    };

    $crawled = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body><a href="/link1">Link1</a></body></html>',
            'https://example.com/custom-parsed' => '<html><body>Custom parsed page</body></html>',
            'https://example.com/link1' => '<html><body>Link1 page</body></html>',
        ])
        ->ignoreRobots()
        ->urlParser($customParser)
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toContain('https://example.com/custom-parsed');
    expect($crawled)->not->toContain('https://example.com/link1');
});

it('should remember settings', function () {
    $crawler = Crawler::create('https://example.com')
        ->depth(10)
        ->limit(10)
        ->userAgent('test/1.2.3');

    expect($crawler->getMaximumDepth())->toBe(10);
    expect($crawler->getTotalCrawlLimit())->toBe(10);
    expect($crawler->getUserAgent())->toBe('test/1.2.3');
});

function javascriptInjectedUrls(): array
{
    return [[
        'url' => 'https://example.com/javascript',
        'foundOn' => 'https://example.com/link1',
    ]];
}

function regularUrls(): array
{
    return [
        ['url' => 'https://example.com/'],
        ['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/link1-prev', 'foundOn' => 'https://example.com/link1'],
        ['url' => 'https://example.com/link1-next', 'foundOn' => 'https://example.com/link1'],
        ['url' => 'https://example.com/link2', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/link3', 'foundOn' => 'https://example.com/link2'],
        ['url' => 'https://example.com/notExists', 'foundOn' => 'https://example.com/link3'],
        ['url' => 'https://external.example.org/', 'foundOn' => 'https://example.com/link1'],
        ['url' => 'https://example.com/dir/link4', 'foundOn' => 'https://example.com/'],
        ['url' => 'https://example.com/dir/link5', 'foundOn' => 'https://example.com/dir/link4'],
        ['url' => 'https://example.com/dir/subdir/link6', 'foundOn' => 'https://example.com/dir/link5'],
    ];
}

it('does not queue urls that are longer than the maximum url length', function (string $page, array $configuration) {
    $crawled = [];

    $crawler = Crawler::create('https://example.com')
        ->fake([
            'https://example.com/' => $page,
            'https://example.com/short' => 'Short',
        ])
        ->ignoreRobots()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        });

    foreach ($configuration as $method) {
        $crawler->{$method}();
    }

    $reason = $crawler->start();

    expect($reason)->toBe(FinishReason::Completed);
    expect($crawled)->toBe(['https://example.com/', 'https://example.com/short']);
    expect($crawler->getCrawlQueue()->getUrlCount())->toBe(2);
})->with([
    'link' => [
        '<a href="/long?'.str_repeat('a', 8192).'">Long</a><a href="/short">Short</a>',
        [],
    ],
    'resource' => [
        '<img src="/long?'.str_repeat('a', 8192).'"><a href="/short">Short</a>',
        ['extractAll'],
    ],
    'sitemap' => [
        '<urlset><url><loc>https://example.com/long?'.str_repeat('a', 8192).'</loc></url><url><loc>https://example.com/short</loc></url></urlset>',
        ['parseSitemaps'],
    ],
]);

it('queues urls up to the maximum url length', function () {
    $longUrl = 'https://example.com/long?'.str_repeat('a', 8192 - strlen('https://example.com/long?'));

    $crawled = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com/' => '<a href="'.$longUrl.'">Long</a>',
            $longUrl => 'Long',
        ])
        ->ignoreRobots()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toBe(['https://example.com/', $longUrl]);
});

it('does not follow a redirect to a url that is longer than the maximum url length', function () {
    $handler = new MockHandler([
        new Response(302, ['Location' => '/long?'.str_repeat('a', 8192)]),
        new Response(200, ['Content-Type' => 'text/html'], 'Long page'),
    ]);

    $crawled = [];
    $failed = [];

    Crawler::create('https://example.com', ['handler' => $handler])
        ->ignoreRobots()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->onFailed(function (string $url, RequestException $exception) use (&$failed) {
            $failed[$url] = $exception->getMessage();
        })
        ->start();

    expect($crawled)->toBe([]);
    expect($failed)->toBe(['https://example.com/' => 'Redirect was not followed because its URL is longer than 8192 bytes']);

    // The redirect target was never requested.
    expect($handler->count())->toBe(1);
});

it('still calls a custom on_redirect callback when following a redirect', function () {
    $handler = new MockHandler([
        new Response(301, ['Location' => 'https://example.com/new-page']),
        new Response(200, ['Content-Type' => 'text/html'], 'New page'),
    ]);

    $redirectedTo = [];
    $crawled = [];

    Crawler::create('https://example.com', [
        'handler' => $handler,
        'allow_redirects' => [
            'track_redirects' => true,
            'on_redirect' => function ($request, $response, $uri) use (&$redirectedTo) {
                $redirectedTo[] = (string) $uri;
            },
        ],
    ])
        ->ignoreRobots()
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($redirectedTo)->toBe(['https://example.com/new-page']);
    expect($crawled)->toBe(['https://example.com/']);
});

it('respects the total execution time limit when a new crawler resumes a stored queue', function () {
    $createCrawler = fn (CrawlQueue $queue) => createCrawler()
        ->fake(fullSiteFakes())
        ->depth(2)
        ->delay(500) // 500ms
        ->crawlQueue($queue)
        ->timeLimit(1)
        ->crawlProfile(new CrawlSubdomains('https://example.com'));

    $queue = new ArrayCrawlQueue;

    $reason = $createCrawler($queue)->start();

    expect($reason)->toBe(FinishReason::TimeLimitReached);
    expect($queue->getExecutionTime())->toBeGreaterThanOrEqual(1);
    expect($queue->hasPendingUrls())->toBeTrue();

    $crawledUrlCount = substr_count(Log::getContents(), 'hasBeenCrawled');

    $queue = unserialize(serialize($queue));

    $crawler = $createCrawler($queue);
    $reason = $crawler->start();

    expectCrawledUrlCount($crawledUrlCount);
    expect($reason)->toBe(FinishReason::TimeLimitReached);
    expect($crawler->getTotalExecutionTime())->toBe($queue->getExecutionTime());
});

it('does not apply the execution time of a previous crawl to a new queue', function () {
    $queue = new ArrayCrawlQueue;
    $queue->addExecutionTime(60);

    $crawler = createCrawler()
        ->fake(fullSiteFakes())
        ->timeLimit(60);

    $reason = $crawler->crawlQueue($queue)->start();

    expectCrawledUrlCount(0);
    expect($reason)->toBe(FinishReason::TimeLimitReached);

    $reason = $crawler->crawlQueue(new ArrayCrawlQueue)->start();

    expect($reason)->toBe(FinishReason::Completed);
});

it('counts the execution time of a crawl that ends with an exception', function () {
    $queue = new ArrayCrawlQueue;

    $crawler = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->crawlQueue($queue)
        ->timeLimit(5);

    $crawler->onCrawled(function () use ($crawler) {
        invade($crawler)->startedAt = time() - 5;

        throw new RuntimeException('Something went wrong');
    });

    expect(fn () => $crawler->start())->toThrow(RuntimeException::class);

    expect($crawler->getCurrentExecutionTime())->toBe(0);
    expect($crawler->getTotalExecutionTime())->toBeGreaterThanOrEqual(5);
    expect($queue->getExecutionTime())->toBeGreaterThanOrEqual(5);

    expect($crawler->start())->toBe(FinishReason::TimeLimitReached);
});

it('ignores a redirect history header sent by the server', function () {
    $handler = HandlerStack::create(new MockHandler([
        new Response(200, [
            'Content-Type' => 'text/html',
            RedirectMiddleware::HISTORY_HEADER => 'x',
            RedirectMiddleware::STATUS_HISTORY_HEADER => '301',
        ], '<html><a href="/relative">Link</a></html>'),
        new Response(200, [
            'Content-Type' => 'text/html',
            RedirectMiddleware::HISTORY_HEADER => 'https://other.example.org/page',
        ], '<html>Relative</html>'),
    ]));

    $crawled = [];

    Crawler::create('https://example.com', ['handler' => $handler])
        ->ignoreRobots()
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$crawled) {
            $crawled[$url] = [
                'foundOnUrl' => $response->foundOnUrl(),
                'history' => $response->redirectHistory(),
                'statusHistory' => $response->header(RedirectMiddleware::STATUS_HISTORY_HEADER),
            ];
        })
        ->start();

    expect($crawled)->toBe([
        'https://example.com/' => ['foundOnUrl' => null, 'history' => [], 'statusHistory' => null],
        'https://example.com/relative' => ['foundOnUrl' => 'https://example.com/', 'history' => [], 'statusHistory' => null],
    ]);
});

it('only keeps the redirects it followed itself in the redirect history', function () {
    $handler = HandlerStack::create(new MockHandler([
        new Response(301, [
            'Location' => 'https://example.com/new-page',
            RedirectMiddleware::HISTORY_HEADER => 'https://other.example.org/first',
        ]),
        new Response(200, [
            'Content-Type' => 'text/html',
            RedirectMiddleware::HISTORY_HEADER => 'https://other.example.org/last',
        ], '<html><a href="child">Link</a></html>'),
        new Response(200, ['Content-Type' => 'text/html'], '<html>Child</html>'),
    ]));

    $crawled = [];

    Crawler::create('https://example.com/old-page', ['handler' => $handler])
        ->ignoreRobots()
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$crawled) {
            $crawled[$url] = [
                'foundOnUrl' => $response->foundOnUrl(),
                'history' => $response->redirectHistory(),
            ];
        })
        ->start();

    expect($crawled)->toBe([
        'https://example.com/old-page' => ['foundOnUrl' => null, 'history' => ['https://example.com/new-page']],
        'https://example.com/child' => ['foundOnUrl' => 'https://example.com/new-page', 'history' => []],
    ]);
});
