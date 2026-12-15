<?php

namespace Spatie\Crawler;

use Exception;
use Generator;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use Spatie\Browsershot\Browsershot;
use Spatie\Crawler\Concerns\ConfiguresRequests;
use Spatie\Crawler\Concerns\HasCrawlLimits;
use Spatie\Crawler\Concerns\HasCrawlObservers;
use Spatie\Crawler\Concerns\HasCrawlQueue;
use Spatie\Crawler\Concerns\HasCrawlScope;
use Spatie\Crawler\CrawlObservers\CollectUrlsObserver;
use Spatie\Crawler\CrawlObservers\CrawlObserverCollection;
use Spatie\Crawler\CrawlQueues\ArrayCrawlQueue;
use Spatie\Crawler\CrawlQueues\TracksExecutionTime;
use Spatie\Crawler\Enums\FinishReason;
use Spatie\Crawler\Enums\ResourceType;
use Spatie\Crawler\Exceptions\InvalidCrawlRequestHandler;
use Spatie\Crawler\Exceptions\MissingJavaScriptRenderer;
use Spatie\Crawler\Handlers\CrawlRequestFailed;
use Spatie\Crawler\Handlers\CrawlRequestFulfilled;
use Spatie\Crawler\JavaScriptRenderers\BrowsershotRenderer;
use Spatie\Crawler\JavaScriptRenderers\JavaScriptRenderer;
use Spatie\Crawler\Throttlers\Throttle;
use Spatie\Crawler\UrlParsers\LinkUrlParser;
use Spatie\Crawler\UrlParsers\SitemapUrlParser;
use Spatie\Crawler\UrlParsers\UrlParser;
use Spatie\Robots\RobotsTxt;

class Crawler
{
    use ConfiguresRequests;
    use HasCrawlLimits;
    use HasCrawlObservers;
    use HasCrawlQueue;
    use HasCrawlScope;

    public const DEFAULT_USER_AGENT = '*';

    // RFC 9309 requires crawlers to parse at least the first 500 KiB of a robots.txt
    protected const MAXIMUM_ROBOTS_TXT_SIZE = 1024 * 500;

    protected string $baseUrl;

    protected int $maximumResponseSize = 1024 * 1024 * 2;

    /**
     * Every queued URL is kept in memory until the crawl ends, so the crawl
     * limits only bound memory usage when the length of a URL is bounded as
     * well. RFC 9110 recommends supporting URIs of at least 8000 octets, and
     * common web servers reject request lines that are longer than this.
     */
    protected int $maximumUrlLength = 8192;

    protected ?int $maximumDepth = null;

    protected bool $respectRobots = true;

    protected bool $rejectNofollowLinks = true;

    protected ?JavaScriptRenderer $javaScriptRenderer = null;

    protected ?RobotsTxt $robotsTxt = null;

    protected string $crawlRequestFulfilledClass;

    protected string $crawlRequestFailedClass;

    protected ?UrlParser $urlParser = null;

    protected int $delayBetweenRequests = 0;

    protected ?Throttle $throttle = null;

    protected array $allowedMimeTypes = [];

    protected string $defaultScheme = 'https';

    protected int $concurrency = 10;

    protected ?array $fakes = null;

    protected bool $shouldStop = false;

    protected ?\Closure $shouldStopCallback = null;

    /**
     * @var array<int, array{
     *     previousHandlers: array<int, callable|int>,
     *     receivedSignals: array<int, mixed>
     * }>
     */
    protected array $signalHandlerStack = [];

    protected int $crawledUrlCount = 0;

    protected int $failedUrlCount = 0;

    /** @var array<string, TransferStats> */
    protected array $transferStats = [];

    /** @var array<int, ResourceType> */
    protected array $extractResourceTypes = [ResourceType::Link];

    public static function create(string $url, array $clientOptions = []): self
    {
        $crawler = new self($clientOptions);

        $crawler->baseUrl = $url;

        return $crawler;
    }

    public function __construct(array $clientOptions = [])
    {
        $merged = array_merge(static::$defaultClientOptions, $clientOptions);

        // A null value explicitly removes a default option
        $this->clientOptions = array_filter($merged, fn ($value) => $value !== null);

        $this->crawlQueue = new ArrayCrawlQueue;
        $this->crawlObservers = new CrawlObserverCollection;
        $this->crawlRequestFulfilledClass = CrawlRequestFulfilled::class;
        $this->crawlRequestFailedClass = CrawlRequestFailed::class;
    }

    // Fluent configuration methods

    public function depth(int $maximumDepth): self
    {
        $this->maximumDepth = $maximumDepth;

        return $this;
    }

    public function concurrency(int $concurrency): self
    {
        $this->concurrency = $concurrency;

        return $this;
    }

    public function delay(int $delayInMilliseconds): self
    {
        $this->delayBetweenRequests = ($delayInMilliseconds * 1000);

        return $this;
    }

    public function throttle(Throttle $throttle): self
    {
        $this->throttle = $throttle;

        return $this;
    }

    public function maxResponseSizeInBytes(int $maximumResponseSizeInBytes): self
    {
        $this->maximumResponseSize = $maximumResponseSizeInBytes;

        return $this;
    }

    public function allowedMimeTypes(array $types): self
    {
        $this->allowedMimeTypes = $types;

        return $this;
    }

    public function defaultScheme(string $defaultScheme): self
    {
        $this->defaultScheme = $defaultScheme;

        return $this;
    }

    public function ignoreRobots(): self
    {
        $this->respectRobots = false;

        return $this;
    }

    public function respectRobots(): self
    {
        $this->respectRobots = true;

        return $this;
    }

    public function followNofollow(): self
    {
        $this->rejectNofollowLinks = false;

        return $this;
    }

    public function rejectNofollowLinks(): self
    {
        $this->rejectNofollowLinks = true;

        return $this;
    }

    // Resource type extraction

    public function alsoExtract(ResourceType ...$types): self
    {
        foreach ($types as $type) {
            if (! in_array($type, $this->extractResourceTypes, true)) {
                $this->extractResourceTypes[] = $type;
            }
        }

        return $this;
    }

    public function extractAll(): self
    {
        $this->extractResourceTypes = ResourceType::cases();

        return $this;
    }

    public function executeJavaScript(?JavaScriptRenderer $renderer = null): self
    {
        if ($renderer === null) {
            if (! class_exists(Browsershot::class)) {
                throw MissingJavaScriptRenderer::browsershotNotInstalled();
            }

            $renderer = new BrowsershotRenderer;
        }

        $this->javaScriptRenderer = $renderer;

        return $this;
    }

    public function doNotExecuteJavaScript(): self
    {
        $this->javaScriptRenderer = null;

        return $this;
    }

    public function urlParser(UrlParser $urlParser): self
    {
        $this->urlParser = $urlParser;

        return $this;
    }

    public function parseSitemaps(): self
    {
        $this->urlParser = new SitemapUrlParser;

        return $this;
    }

    public function fake(array $fakes): self
    {
        $this->fakes = $fakes;

        return $this;
    }

    /**
     * Register a callback that is evaluated before scheduling each next request.
     * Returning true interrupts the crawl and makes start() return FinishReason::Interrupted.
     *
     * @param  callable(self):bool  $shouldStopCallback
     */
    public function shouldStopCallback(callable $shouldStopCallback): self
    {
        $this->shouldStopCallback = $shouldStopCallback instanceof \Closure
            ? $shouldStopCallback
            : \Closure::fromCallable($shouldStopCallback);

        return $this;
    }

    public function start(): FinishReason
    {
        $this->shouldStop = false;
        $this->crawledUrlCount = 0;
        $this->failedUrlCount = 0;
        $this->currentUrlCount = 0;
        $this->startedAt = time();

        $baseUrl = $this->normalizeBaseUrl($this->baseUrl);
        $this->baseUrl = $baseUrl;

        $this->totalUrlCount = $this->crawlQueue->getProcessedUrlCount();

        if ($this->crawlQueue instanceof TracksExecutionTime) {
            $this->executionTime = $this->crawlQueue->getExecutionTime();
        }

        $client = $this->buildClient();

        $this->resolveScope();

        $this->robotsTxt = $this->respectRobots && $this->isInCrawlScope($this->baseUrl)
            ? $this->createRobotsTxt($client)
            : null;

        $this->addToCrawlQueue(new CrawlUrl($this->baseUrl));

        $this->registerSignalHandlers();

        try {
            $this->startCrawlingQueue($client);

            $finishReason = match (true) {
                $this->shouldStop => FinishReason::Interrupted,
                $this->reachedCrawlLimits() => FinishReason::CrawlLimitReached,
                $this->reachedTimeLimits() => FinishReason::TimeLimitReached,
                default => FinishReason::Completed,
            };

            $this->crawlObservers->finishedCrawling($finishReason, $this->getCrawlProgress());

            return $finishReason;
        } finally {
            $this->recordExecutionTime();

            $this->unregisterSignalHandlers();
        }
    }

    /** @return array<CrawledUrl> */
    public function foundUrls(): array
    {
        $collector = new CollectUrlsObserver;

        $this->crawlObservers->addObserver($collector);

        $this->start();

        return $collector->getUrls();
    }

    public function fulfilledHandler(string $crawlRequestFulfilledClass): self
    {
        $baseClass = CrawlRequestFulfilled::class;

        if (! is_subclass_of($crawlRequestFulfilledClass, $baseClass)) {
            throw InvalidCrawlRequestHandler::doesNotExtendBaseClass($crawlRequestFulfilledClass, $baseClass);
        }

        $this->crawlRequestFulfilledClass = $crawlRequestFulfilledClass;

        return $this;
    }

    public function failedHandler(string $crawlRequestFailedClass): self
    {
        $baseClass = CrawlRequestFailed::class;

        if (! is_subclass_of($crawlRequestFailedClass, $baseClass)) {
            throw InvalidCrawlRequestHandler::doesNotExtendBaseClass($crawlRequestFailedClass, $baseClass);
        }

        $this->crawlRequestFailedClass = $crawlRequestFailedClass;

        return $this;
    }

    // Getters

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function getMaximumDepth(): ?int
    {
        return $this->maximumDepth;
    }

    public function getMaximumResponseSize(): int
    {
        return $this->maximumResponseSize;
    }

    public function getDelayBetweenRequests(): int
    {
        return $this->delayBetweenRequests;
    }

    public function getThrottle(): ?Throttle
    {
        return $this->throttle;
    }

    public function getAllowedMimeTypes(): array
    {
        return $this->allowedMimeTypes;
    }

    public function isMimeTypeAllowedToParse(string $contentType): bool
    {
        if ($contentType === '' || $this->allowedMimeTypes === []) {
            return true;
        }

        foreach ($this->allowedMimeTypes as $allowedType) {
            if (stristr($contentType, $allowedType) !== false) {
                return true;
            }
        }

        return false;
    }

    public function getDefaultScheme(): string
    {
        return $this->defaultScheme;
    }

    public function mustRespectRobots(): bool
    {
        return $this->respectRobots;
    }

    public function mustRejectNofollowLinks(): bool
    {
        return $this->rejectNofollowLinks;
    }

    public function getRobotsTxt(): ?RobotsTxt
    {
        return $this->robotsTxt;
    }

    public function getUrlParser(): UrlParser
    {
        if ($this->urlParser !== null) {
            return $this->urlParser;
        }

        return new LinkUrlParser($this->rejectNofollowLinks, $this->extractResourceTypes);
    }

    public function getJavaScriptRenderer(): ?JavaScriptRenderer
    {
        return $this->javaScriptRenderer;
    }

    public function mayExecuteJavascript(): bool
    {
        return $this->javaScriptRenderer !== null;
    }

    public function setTransferStats(string $url, TransferStats $stats): void
    {
        $this->transferStats[$url] = $stats;
    }

    public function getTransferStats(string $url): ?TransferStats
    {
        return $this->transferStats[$url] ?? null;
    }

    public function recordCrawled(): void
    {
        $this->crawledUrlCount++;
    }

    public function recordFailed(): void
    {
        $this->failedUrlCount++;
    }

    public function getCrawlProgress(): CrawlProgress
    {
        return new CrawlProgress(
            urlsCrawled: $this->crawledUrlCount,
            urlsFailed: $this->failedUrlCount,
            urlsFound: $this->crawlQueue->getUrlCount(),
            urlsPending: $this->crawlQueue->getPendingUrlCount(),
        );
    }

    public function hasReachedLimits(): bool
    {
        return $this->shouldStop
            || $this->reachedCrawlLimits()
            || $this->reachedTimeLimits();
    }

    public function isInterrupted(): bool
    {
        return $this->shouldStop;
    }

    public function applyDelay(): void
    {
        if ($this->throttle !== null) {
            $this->throttle->sleep();

            return;
        }

        usleep($this->delayBetweenRequests);
    }

    // Internal methods

    protected function normalizeBaseUrl(string $baseUrl): string
    {
        $parsed = parse_url($baseUrl);

        if (! isset($parsed['scheme'])) {
            $baseUrl = $this->defaultScheme.'://'.$baseUrl;
        }

        $parsed = parse_url($baseUrl);

        if (! isset($parsed['path']) || $parsed['path'] === '') {
            $baseUrl .= '/';
        }

        return $baseUrl;
    }

    protected function startCrawlingQueue(Client $client): void
    {
        while (
            $this->shouldStop === false &&
            $this->reachedCrawlLimits() === false &&
            $this->reachedTimeLimits() === false &&
            $this->crawlQueue->hasPendingUrls()
        ) {
            $pool = new Pool($client, $this->getCrawlRequests(), [
                'concurrency' => $this->concurrency,
                'fulfilled' => $this->forgetTransferStatsAfter(new $this->crawlRequestFulfilledClass($this)),
                'rejected' => $this->forgetTransferStatsAfter(new $this->crawlRequestFailedClass($this)),
            ]);

            $promise = $pool->promise();

            $promise->wait();
        }
    }

    /**
     * The transfer stats of a request are only needed by its handler. Keeping
     * them any longer would make memory usage grow with every crawled URL.
     */
    protected function forgetTransferStatsAfter(callable $handler): \Closure
    {
        return function (mixed $result, mixed $index) use ($handler): void {
            $id = $index instanceof CrawlUrl ? $index->id : $index;
            $url = $index instanceof CrawlUrl ? $index->url : null;

            try {
                $handler($result, $id);
            } finally {
                unset($this->transferStats[$url ?? $this->crawlQueue->getUrlById($id)->url]);
            }
        };
    }

    protected function recordExecutionTime(): void
    {
        $currentExecutionTime = $this->getCurrentExecutionTime();

        $this->executionTime += $currentExecutionTime;
        $this->startedAt = null;

        if ($this->crawlQueue instanceof TracksExecutionTime) {
            $this->crawlQueue->addExecutionTime($currentExecutionTime);
        }
    }

    protected function createRobotsTxt(Client $client): RobotsTxt
    {
        try {
            $parsed = parse_url($this->baseUrl);
            $robotsUrl = ($parsed['scheme'] ?? 'https').'://'.($parsed['host'] ?? '').(isset($parsed['port']) ? ':'.$parsed['port'] : '').'/robots.txt';
            // robots.txt has its own size limit; one cut to the page limit could
            // lose rules or end in a rule that matches more than the site meant.
            $response = $client->get($robotsUrl, [
                'crawler_maximum_response_size' => self::MAXIMUM_ROBOTS_TXT_SIZE + 1,
            ]);

            return new RobotsTxt($this->readRobotsTxt($response->getBody()));
        } catch (Exception $exception) {
            return new RobotsTxt('');
        }
    }

    protected function readRobotsTxt(StreamInterface $bodyStream): string
    {
        if ($bodyStream->isSeekable()) {
            $bodyStream->rewind();
        }

        $content = Utils::copyToString($bodyStream, self::MAXIMUM_ROBOTS_TXT_SIZE + 1);

        if (strlen($content) <= self::MAXIMUM_ROBOTS_TXT_SIZE) {
            return $content;
        }

        // Ignore everything from the line that crosses the limit: a rule
        // that is cut short would match more URLs than the site intended.
        return substr($content, 0, (int) strrpos($content, "\n"));
    }

    protected function isAllowedByRobotsTxt(string $url): bool
    {
        if (! $this->respectRobots || $this->robotsTxt === null) {
            return true;
        }

        return $this->robotsTxt->allows($url, $this->getUserAgent());
    }

    protected function getCrawlRequests(): Generator
    {
        $depthOfThisPool = null;

        while (
            $this->shouldStop === false &&
            $this->reachedCrawlLimits() === false &&
            $this->reachedTimeLimits() === false &&
            $crawlUrl = $this->crawlQueue->getPendingUrl()
        ) {
            // A URL keeps the depth of the first page that links to it. With a depth
            // limit that must be its shortest path, so a deeper request may only start
            // once every shallower one has been handled and its links are in the queue.
            if ($this->maximumDepth !== null) {
                $depthOfThisPool ??= $crawlUrl->depth;

                if ($crawlUrl->depth > $depthOfThisPool) {
                    break;
                }
            }

            if ($this->shouldStopCallback !== null && ($this->shouldStopCallback)($this)) {
                $this->shouldStop = true;

                break;
            }

            if ($this->crawlQueue->hasAlreadyBeenProcessed($crawlUrl)) {
                $this->crawlQueue->markAsProcessed($crawlUrl);

                continue;
            }

            $url = $this->normalizeUrlForCrawling($crawlUrl->url);

            $shouldCrawl = $this->matchesAlwaysCrawl($url)
                || ($this->isAllowedByRobotsTxt($url) && $this->getCrawlProfile()->shouldCrawl($url));

            if (! $shouldCrawl) {
                $this->crawlQueue->markAsProcessed($crawlUrl);

                continue;
            }

            try {
                $request = new Request('GET', $crawlUrl->url);
            } catch (InvalidArgumentException $exception) {
                // URLs from custom parsers, custom queues or the start URL may be
                // rejected by PSR-7. Fail that URL instead of the whole crawl.
                $this->crawlQueue->markAsProcessed($crawlUrl);

                $exception = new RequestException(
                    "Malformed URL `{$crawlUrl->url}`: {$exception->getMessage()}",
                    new Request('GET', ''),
                    previous: $exception,
                );

                $this->recordFailed();
                $this->crawlObservers->crawlFailed($crawlUrl, $exception, $this->getCrawlProgress());

                continue;
            }

            $this->crawlObservers->willCrawl($crawlUrl);

            $this->totalUrlCount++;
            $this->currentUrlCount++;
            $this->crawlQueue->markAsProcessed($crawlUrl);

            // Carry the crawl URL through the pool so cleanup does not need to look it up again.
            yield $crawlUrl => function (array $options) use ($crawlUrl, $request) {
                // Guzzle reports stats per hop, under a URI that can be spelled
                // differently than the crawl URL (encoding, redirects). Storing
                // them under the crawl URL lets the handlers find the last hop.
                $options[RequestOptions::ON_STATS] = function (TransferStats $stats) use ($crawlUrl) {
                    $this->setTransferStats($crawlUrl->url, $stats);

                    if ($this->throttle !== null) {
                        $this->throttle->recordResponseTime($stats->getTransferTime());
                    }
                };

                return $this->client->sendAsync($request, $options);
            };
        }
    }

    protected function registerSignalHandlers(): void
    {
        if (! $this->canHandleSignals()) {
            return;
        }

        pcntl_async_signals(true);

        $previousSignalHandlers = [];
        $receivedSignals = [];

        foreach ([SIGINT, SIGTERM] as $signal) {
            $previousHandler = pcntl_signal_get_handler($signal);

            if (! is_int($previousHandler) && ! is_callable($previousHandler)) {
                continue;
            }

            $previousSignalHandlers[$signal] = $previousHandler;

            pcntl_signal($signal, function (int $signal, mixed $signalInfo = null) use (&$receivedSignals) {
                $this->shouldStop = true;
                $receivedSignals[$signal] = $signalInfo;
            });
        }

        $this->signalHandlerStack[] = [
            'previousHandlers' => $previousSignalHandlers,
            'receivedSignals' => &$receivedSignals,
        ];
    }

    protected function unregisterSignalHandlers(): void
    {
        if (! $this->canHandleSignals()) {
            return;
        }

        $signalHandlers = array_pop($this->signalHandlerStack);

        foreach ($signalHandlers['previousHandlers'] as $signal => $previousHandler) {
            pcntl_signal($signal, $previousHandler);
        }

        foreach ($signalHandlers['receivedSignals'] as $signal => $signalInfo) {
            $previousHandler = $signalHandlers['previousHandlers'][$signal];

            if (is_callable($previousHandler)) {
                $previousHandler($signal, $signalInfo);
            }
        }
    }

    protected function canHandleSignals(): bool
    {
        return extension_loaded('pcntl')
            && function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_signal_get_handler');
    }
}
