<?php

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\CrawlProgress;
use Spatie\Crawler\CrawlQueues\ArrayCrawlQueue;
use Spatie\Crawler\CrawlQueues\CrawlQueue;
use Spatie\Crawler\CrawlResponse;
use Spatie\Crawler\CrawlUrl;
use Spatie\Crawler\Enums\FinishReason;
use Spatie\Crawler\Enums\ResourceType;
use Spatie\Crawler\Exceptions\UrlNotFoundByIndex;
use Spatie\Crawler\Test\TestServer\TestServer;
use Spatie\Crawler\Throttlers\AdaptiveThrottle;
use Spatie\Crawler\Throttlers\FixedDelayThrottle;
use Spatie\Crawler\Throttlers\Throttle;
use Spatie\Crawler\TransferStatistics;

beforeAll(function () {
    TestServer::start();
});

afterAll(function () {
    TestServer::stop();
});

it('crawls a site and discovers all linked pages', function () {
    $urls = Crawler::create(TestServer::baseUrl())
        ->ignoreRobots()
        ->depth(1)
        ->concurrency(1)
        ->foundUrls();

    $paths = array_map(fn ($crawledUrl) => parse_url($crawledUrl->url, PHP_URL_PATH), $urls);
    sort($paths);

    expect(array_values($paths))->toBe(['/', '/page1', '/page2', '/page3', '/slow']);

    // All pages should return 200.
    expect($urls)->each(fn ($url) => $url->status->toBe(200));

    // Child pages should have the homepage as foundOnUrl.
    $page1 = array_values(array_filter($urls, fn ($crawledUrl) => str_contains($crawledUrl->url, '/page1')))[0] ?? null;
    expect($page1->foundOnUrl)->toBe(TestServer::baseUrl().'/');
    expect($page1->depth)->toBe(1);
});

it('adaptive throttle records real response times', function () {
    $throttle = new AdaptiveThrottle(minDelayMs: 10, maxDelayMs: 5000);

    Crawler::create(TestServer::baseUrl().'/slow')
        ->ignoreRobots()
        ->depth(0)
        ->concurrency(1)
        ->throttle($throttle)
        ->onCrawled(function () {})
        ->start();

    $currentDelay = invade($throttle)->currentDelayMs;

    // The /slow endpoint has a 300ms delay, so the recorded transfer time
    // should push currentDelayMs well above the 10ms minimum.
    expect($currentDelay)->toBeGreaterThan(50);
});

it('fixed delay throttle works with real requests', function () {
    $start = microtime(true);

    Crawler::create(TestServer::baseUrl())
        ->ignoreRobots()
        ->depth(0)
        ->concurrency(1)
        ->throttle(new FixedDelayThrottle(200))
        ->onCrawled(function () {})
        ->start();

    $elapsed = (microtime(true) - $start) * 1000;

    expect($elapsed)->toBeGreaterThan(150);
});

it('url normalization deduplicates across a real crawl', function () {
    $crawled = [];

    Crawler::create(TestServer::baseUrl())
        ->ignoreRobots()
        ->depth(1)
        ->concurrency(1)
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    $page1Crawls = array_filter($crawled, fn (string $url) => str_contains($url, '/page1'));

    expect($page1Crawls)->toHaveCount(1);
});

it('graceful shutdown stops a real crawl', function () {
    $crawled = [];
    $finishedCalled = false;

    $crawler = Crawler::create(TestServer::baseUrl())
        ->ignoreRobots()
        ->depth(3)
        ->concurrency(1)
        ->onCrawled(function (string $url) use (&$crawled, &$crawler) {
            $crawled[] = $url;

            if (count($crawled) === 1) {
                invade($crawler)->shouldStop = true;
            }
        })
        ->onFinished(function () use (&$finishedCalled) {
            $finishedCalled = true;
        });

    $crawler->start();

    // A full crawl at depth 3 would visit many pages; stopping after the first
    // should result in significantly fewer.
    expect(count($crawled))->toBeLessThan(5);
    expect(count($crawled))->toBeGreaterThanOrEqual(1);
    expect($finishedCalled)->toBeTrue();
});

it('throttle is called on real failed requests', function () {
    $sleepCount = 0;

    $throttle = new class($sleepCount) implements Throttle
    {
        public function __construct(protected int &$sleepCount) {}

        public function sleep(): void
        {
            $this->sleepCount++;
        }

        public function recordResponseTime(float $seconds): void {}
    };

    Crawler::create(TestServer::baseUrl().'/link-to-404')
        ->ignoreRobots()
        ->depth(1)
        ->concurrency(1)
        ->throttle($throttle)
        ->onCrawled(function () {})
        ->onFailed(function () {})
        ->start();

    // sleep() should be called for both the parent page (fulfilled) and the 404 (failed).
    expect($sleepCount)->toBeGreaterThanOrEqual(2);
});

it('reports a failed request that reaches the crawl limit', function (string $limitMethod) {
    $failed = [];
    $finished = [];

    $crawler = Crawler::create(TestServer::baseUrl().'/link-to-404')
        ->ignoreRobots()
        ->concurrency(1)
        ->{$limitMethod}(2)
        ->onFailed(function (
            string $url,
            RequestException $exception,
            CrawlProgress $progress,
            ?string $foundOnUrl,
            ?string $linkText,
            ?ResourceType $resourceType,
            ?TransferStatistics $transferStats,
        ) use (&$failed) {
            expect((string) $exception->getRequest()->getUri())->toBe($url);
            expect($exception->getResponse()->getStatusCode())->toBe(404);
            expect($progress->urlsCrawled)->toBe(1);
            expect($progress->urlsFailed)->toBe(1);
            expect($foundOnUrl)->toBe(TestServer::baseUrl().'/link-to-404');
            expect($linkText)->toBe('Broken link');
            expect($resourceType)->toBe(ResourceType::Link);
            expect($transferStats)->toBeInstanceOf(TransferStatistics::class);

            $failed[] = $url;
        })
        ->onFinished(function (FinishReason $reason, CrawlProgress $progress) use (&$finished) {
            $finished[] = [$reason, $progress->urlsCrawled, $progress->urlsFailed];
        });

    expect($crawler->hasReachedLimits())->toBeFalse();

    $reason = $crawler->start();

    expect($reason)->toBe(FinishReason::CrawlLimitReached);
    expect($crawler->hasReachedLimits())->toBeTrue();
    expect($crawler->isInterrupted())->toBeFalse();
    expect($failed)->toBe([TestServer::baseUrl().'/not-found']);
    expect($finished)->toBe([[
        FinishReason::CrawlLimitReached,
        1,
        1,
    ]]);
})->with(['limit', 'limitPerExecution']);

it('reports concurrent failures that reach the crawl limit and does not schedule further urls', function (string $limitMethod) {
    $failed = [];
    $crawled = [];
    $requested = [];
    $finished = null;

    $trackRequests = Middleware::mapRequest(function ($request) use (&$requested) {
        $requested[] = (string) $request->getUri();

        return $request;
    });

    $reason = Crawler::create(TestServer::baseUrl().'/link-to-two-404s')
        ->ignoreRobots()
        ->concurrency(10)
        ->{$limitMethod}(3)
        ->middleware($trackRequests, 'track-requests')
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->onFailed(function (string $url) use (&$failed) {
            $failed[] = $url;
        })
        ->onFinished(function (FinishReason $reason, CrawlProgress $progress) use (&$finished) {
            $finished = [$reason, $progress->urlsCrawled, $progress->urlsFailed];
        })
        ->start();

    expect($reason)->toBe(FinishReason::CrawlLimitReached);
    expect($crawled)->toBe([TestServer::baseUrl().'/link-to-two-404s']);
    expect($failed)->toEqualCanonicalizing([
        TestServer::baseUrl().'/not-found-a',
        TestServer::baseUrl().'/not-found-b',
    ]);
    expect($finished)->toBe([
        FinishReason::CrawlLimitReached,
        1,
        2,
    ]);
    expect($requested)->toEqualCanonicalizing([
        TestServer::baseUrl().'/link-to-two-404s',
        TestServer::baseUrl().'/not-found-a',
        TestServer::baseUrl().'/not-found-b',
    ]);
})->with(['limit', 'limitPerExecution']);

it('keeps total and per execution limits when resuming after concurrent failures', function () {
    $failed = [];
    $finished = [];

    $crawler = Crawler::create(TestServer::baseUrl().'/link-to-two-404s')
        ->ignoreRobots()
        ->concurrency(10)
        ->limit(4)
        ->limitPerExecution(3)
        ->onFailed(function (string $url) use (&$failed) {
            $failed[] = $url;
        })
        ->onFinished(function (FinishReason $reason, CrawlProgress $progress) use (&$finished) {
            $finished[] = [$reason, $progress->urlsCrawled, $progress->urlsFailed];
        });

    expect($crawler->start())->toBe(FinishReason::CrawlLimitReached);
    expect($crawler->getTotalCrawlCount())->toBe(3);
    expect($crawler->getCurrentCrawlCount())->toBe(3);
    expect($crawler->getCrawlProgress()->urlsPending)->toBe(1);

    expect($crawler->start())->toBe(FinishReason::CrawlLimitReached);
    expect($crawler->getTotalCrawlCount())->toBe(4);
    expect($crawler->getCurrentCrawlCount())->toBe(1);
    expect($crawler->getCrawlProgress()->urlsPending)->toBe(0);

    expect($crawler->start())->toBe(FinishReason::CrawlLimitReached);
    expect($crawler->getTotalCrawlCount())->toBe(4);
    expect($crawler->getCurrentCrawlCount())->toBe(0);
    expect($crawler->getCrawlProgress()->urlsPending)->toBe(0);

    expect($failed)->toEqualCanonicalizing([
        TestServer::baseUrl().'/not-found-a',
        TestServer::baseUrl().'/not-found-b',
    ]);
    expect($finished)->toBe([
        [FinishReason::CrawlLimitReached, 1, 2],
        [FinishReason::CrawlLimitReached, 1, 0],
        [FinishReason::CrawlLimitReached, 0, 0],
    ]);
});

it('respects robots.txt over real http', function () {
    $crawled = [];

    Crawler::create(TestServer::baseUrl().'/link-to-secret')
        ->respectRobots()
        ->depth(1)
        ->concurrency(1)
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    $secretCrawls = array_filter($crawled, fn (string $url) => str_contains($url, '/secret'));

    expect($secretCrawls)->toBeEmpty();
});

it('reads robots.txt beyond the maximum response size of pages', function () {
    $crawled = [];

    Crawler::create(TestServer::baseUrl().'/link-to-secret')
        ->maxResponseSizeInBytes(512)
        ->depth(1)
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect(array_filter($crawled, fn (string $url) => str_contains($url, '/secret')))->toBeEmpty();
});

it('respects depth limits with real http', function () {
    $crawled = [];

    Crawler::create(TestServer::baseUrl().'/deep/1')
        ->ignoreRobots()
        ->depth(2)
        ->concurrency(1)
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    // depth(2) from /deep/1 should reach /deep/1, /deep/2, /deep/3 but not /deep/4.
    expect($crawled)->toHaveCount(3);
    expect($crawled)->each->toMatch('/\/deep\/[123]$/');
});

it('exposes transfer stats on crawl response', function () {
    $stats = null;

    Crawler::create(TestServer::baseUrl())
        ->ignoreRobots()
        ->depth(0)
        ->concurrency(1)
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$stats) {
            $stats = $response->transferStats();
        })
        ->start();

    expect($stats)->toBeInstanceOf(TransferStatistics::class);
    expect($stats->transferTimeInMs())->toBeGreaterThan(0);
});

it('releases the transfer stats once a request has been handled', function (int $concurrency, bool $numericIds) {
    $storedStats = [];
    $crawled = [];
    $failed = [];

    $crawler = Crawler::create(TestServer::baseUrl().'/link-to-404')
        ->ignoreRobots()
        ->concurrency($concurrency)
        ->limit(2)
        ->crawlQueue(new class($numericIds) extends ArrayCrawlQueue
        {
            public function __construct(protected bool $numericIds) {}

            public function add(CrawlUrl $crawlUrl): CrawlQueue
            {
                parent::add($crawlUrl);

                if ($this->numericIds) {
                    $crawlUrl->id = $this->getUrlCount();
                }

                return $this;
            }

            public function getPendingUrl(): ?CrawlUrl
            {
                $crawlUrl = parent::getPendingUrl();

                return $crawlUrl === null ? null : unserialize(serialize($crawlUrl));
            }

            public function getUrlById(mixed $id): CrawlUrl
            {
                foreach ($this->urls as $key => $crawlUrl) {
                    if ($crawlUrl->id !== $id) {
                        continue;
                    }

                    unset($this->urls[$key]);

                    return unserialize(serialize($crawlUrl));
                }

                throw new UrlNotFoundByIndex;
            }
        });

    $crawler
        ->onCrawled(function (string $url, CrawlResponse $response, CrawlProgress $progress) use ($crawler, &$storedStats, &$crawled) {
            $storedStats[$url] = $crawler->getTransferStats($url);
            $crawled[] = [$url, $response->foundOnUrl(), $response->depth(), $progress->urlsCrawled];
        })
        ->onFailed(function (
            string $url,
            RequestException $exception,
            CrawlProgress $progress,
            ?string $foundOnUrl,
            ?string $linkText,
            ?ResourceType $resourceType,
            ?TransferStatistics $transferStats,
        ) use ($crawler, &$storedStats, &$failed) {
            $storedStats[$url] = $crawler->getTransferStats($url);
            expect((string) $exception->getRequest()->getUri())->toBe($url);
            expect($transferStats)->toBeInstanceOf(TransferStatistics::class);

            $failed[] = [$url, $foundOnUrl, $linkText, $resourceType, $progress->urlsFailed];
        })
        ->start();

    expect($crawled)->toBe([[TestServer::baseUrl().'/link-to-404', null, 0, 1]]);
    expect($failed)->toBe([[
        TestServer::baseUrl().'/not-found',
        TestServer::baseUrl().'/link-to-404',
        'Broken link',
        ResourceType::Link,
        1,
    ]]);
    expect($storedStats)->toHaveCount(2);
    expect($storedStats)->each->not->toBeNull();

    expect(invade($crawler)->transferStats)->toBe([]);
})->with([1, 5])->with([false, true]);

it('releases transfer stats when an observer throws', function (string $path, string $callback) {
    $exception = new RuntimeException('Observer failed');
    $calls = 0;
    $crawler = Crawler::create(TestServer::baseUrl().$path)
        ->ignoreRobots()
        ->depth(0)
        ->{$callback}(function () use ($exception, &$calls) {
            $calls++;

            throw $exception;
        });

    expect(fn () => $crawler->start())->toThrow($exception);
    expect($calls)->toBe(1);
    expect(invade($crawler)->transferStats)->toBe([]);
})->with([
    ['/', 'onCrawled'],
    ['/not-found', 'onFailed'],
]);

it('does not keep the transfer stats of redirects', function () {
    $stats = null;
    $redirectStats = 'not_called';

    $crawler = Crawler::create(TestServer::baseUrl().'/redirect-to-page1')
        ->ignoreRobots()
        ->depth(0)
        ->concurrency(1);

    $crawler
        ->onCrawled(function (string $url, CrawlResponse $response) use ($crawler, &$stats, &$redirectStats) {
            $stats = $response->transferStats();
            $redirectStats = $crawler->getTransferStats(TestServer::baseUrl().'/page1');
        })
        ->start();

    expect($stats)->toBeInstanceOf(TransferStatistics::class);
    expect($redirectStats)->toBeNull();
    expect(invade($crawler)->transferStats)->toBe([]);
});

it('applies custom guzzle middleware to requests', function () {
    $requestedUrls = [];

    $trackRequests = Middleware::mapRequest(function ($request) use (&$requestedUrls) {
        $requestedUrls[] = (string) $request->getUri();

        return $request->withHeader('X-Custom-Middleware', 'applied');
    });

    Crawler::create(TestServer::baseUrl())
        ->ignoreRobots()
        ->depth(0)
        ->concurrency(1)
        ->middleware($trackRequests, 'track-requests')
        ->onCrawled(function () {})
        ->start();

    expect($requestedUrls)->toHaveCount(1);
    expect($requestedUrls[0])->toContain(TestServer::baseUrl());
});

it('exposes transfer stats for urls that are encoded differently by guzzle', function () {
    $crawled = [];
    $failed = [];

    Crawler::create(TestServer::baseUrl().'/link-to-unencoded-urls')
        ->ignoreRobots()
        ->concurrency(1)
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$crawled) {
            $crawled[$url] = $response->transferStats();
        })
        ->onFailed(function (
            string $url,
            RequestException $exception,
            CrawlProgress $progress,
            ?string $foundOnUrl,
            ?string $linkText,
            ?ResourceType $resourceType,
            ?TransferStatistics $transferStats,
        ) use (&$failed) {
            $failed[$url] = $transferStats;
        })
        ->start();

    $crawledUrl = TestServer::baseUrl().'/page with space';
    $failedUrl = TestServer::baseUrl().'/not found with space';

    expect($crawled)->toHaveKey($crawledUrl);
    expect($crawled[$crawledUrl])->toBeInstanceOf(TransferStatistics::class);
    expect($crawled[$crawledUrl]->effectiveUri())->toBe(TestServer::baseUrl().'/page%20with%20space');

    expect($failed)->toHaveKey($failedUrl);
    expect($failed[$failedUrl])->toBeInstanceOf(TransferStatistics::class);
    expect($failed[$failedUrl]->effectiveUri())->toBe(TestServer::baseUrl().'/not%20found%20with%20space');
});

it('exposes the transfer stats of the final request after a redirect', function () {
    $stats = null;

    Crawler::create(TestServer::baseUrl().'/redirect-to-page1')
        ->ignoreRobots()
        ->depth(0)
        ->concurrency(1)
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$stats) {
            $stats = $response->transferStats();
        })
        ->start();

    expect($stats)->toBeInstanceOf(TransferStatistics::class);
    expect($stats->effectiveUri())->toBe(TestServer::baseUrl().'/page1');
});

it('does not buffer more than the maximum response size', function () {
    $crawled = [];

    Crawler::create(TestServer::baseUrl().'/large')
        ->ignoreRobots()
        ->depth(1)
        ->concurrency(1)
        ->maxResponseSizeInBytes(1024)
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$crawled) {
            $crawled[parse_url($url, PHP_URL_PATH)] = [
                strlen($response->body()),
                $response->toPsrResponse()->getBody()->getSize(),
            ];
        })
        ->start();

    // The truncated page is still crawled and the link in its first bytes is followed.
    expect($crawled)->toHaveKeys(['/large', '/page1']);
    expect($crawled['/large'])->toBe([1024, 1024]);
});

it('applies its own maximum response size on a shared handler stack', function () {
    $stack = HandlerStack::create();
    $bodySizes = [];

    foreach ([1024, 2048] as $maximumResponseSize) {
        Crawler::create(TestServer::baseUrl().'/large', ['handler' => $stack])
            ->ignoreRobots()
            ->depth(0)
            ->maxResponseSizeInBytes($maximumResponseSize)
            ->onCrawled(function (string $url, CrawlResponse $response) use (&$bodySizes) {
                $bodySizes[] = strlen($response->body());
            })
            ->start();
    }

    expect($bodySizes)->toBe([1024, 2048]);
});

it('applies the request timeout to the entire response when streaming', function () {
    $crawled = [];
    $failed = [];

    Crawler::create(TestServer::baseUrl().'/slow-body')
        ->ignoreRobots()
        ->depth(0)
        ->stream()
        ->requestTimeout(1)
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->onFailed(function (string $url) use (&$failed) {
            $failed[] = $url;
        })
        ->start();

    // The /slow-body endpoint needs 3 seconds to send its body.
    expect($crawled)->toBeEmpty();
    expect($failed)->toBe([TestServer::baseUrl().'/slow-body']);
});

it('stops a streamed response at the maximum response size', function () {
    $bodies = [];

    Crawler::create(TestServer::baseUrl().'/large-body')
        ->ignoreRobots()
        ->depth(1)
        ->stream()
        ->maxResponseSizeInBytes(1024)
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$bodies) {
            $bodies[parse_url($url, PHP_URL_PATH)] = $response->body();
        })
        ->start();

    expect(strlen($bodies['/large-body']))->toBe(1024);
    expect($bodies)->toHaveKey('/page1');
});

it('does not download the body of a response that allowedMimeTypes excludes', function () {
    $bodySizes = [];

    Crawler::create(TestServer::baseUrl().'/large-download')
        ->ignoreRobots()
        ->allowedMimeTypes(['text/html'])
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$bodySizes) {
            $bodySizes[$url] = $response->toPsrResponse()->getBody()->getSize();
        })
        ->start();

    expect($bodySizes)->toBe([TestServer::baseUrl().'/large-download' => 0]);
});

it('applies the request timeout to a whole redirect chain', function () {
    $crawled = [];
    $failed = [];

    Crawler::create(TestServer::baseUrl().'/slow-redirect-3')
        ->ignoreRobots()
        ->depth(0)
        ->requestTimeout(1)
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->onFailed(function (string $url) use (&$failed) {
            $failed[] = $url;
        })
        ->start();

    // Every hop answers within the timeout, the chain as a whole does not
    expect($crawled)->toBeEmpty();
    expect($failed)->toBe([TestServer::baseUrl().'/slow-redirect-3']);
});
