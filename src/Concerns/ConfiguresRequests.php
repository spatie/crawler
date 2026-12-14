<?php

namespace Spatie\Crawler\Concerns;

use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RedirectMiddleware;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Spatie\Crawler\CrawlProfiles\CrawlInternalUrls;
use Spatie\Crawler\Faking\FakeHandler;
use Spatie\Crawler\LimitedCookieJar;

trait ConfiguresRequests
{
    protected array $extraHeaders = [];

    protected ?int $connectTimeout = null;

    protected ?int $requestTimeout = null;

    protected ?string $basicAuthUsername = null;

    protected ?string $basicAuthPassword = null;

    protected ?string $authToken = null;

    protected string $authTokenType = 'Bearer';

    protected ?bool $verifySsl = null;

    protected ?string $proxy = null;

    protected ?array $cookies = null;

    protected ?string $cookieDomain = null;

    protected array $queryParameters = [];

    /** @var array<int, string> */
    protected array $credentialHosts = [];

    protected ?string $userAgent = null;

    protected bool $streamResponses = false;

    protected array $clientOptions;

    protected ?Client $client = null;

    /** @var array<array{callable, string}> */
    protected array $middlewares = [];

    protected int $retryTimes = 0;

    protected int $retryDelayMs = 500;

    protected static array $defaultClientOptions = [
        RequestOptions::COOKIES => true,
        RequestOptions::CONNECT_TIMEOUT => 10,
        RequestOptions::TIMEOUT => 10,
        RequestOptions::ALLOW_REDIRECTS => ['track_redirects' => true],
        RequestOptions::HEADERS => [
            'User-Agent' => self::DEFAULT_USER_AGENT,
        ],
    ];

    public function userAgent(string $userAgent): self
    {
        $this->userAgent = $userAgent;

        return $this;
    }

    public function headers(array $headers): self
    {
        $this->extraHeaders = array_merge($this->extraHeaders, $headers);

        return $this;
    }

    public function connectTimeout(int $connectTimeoutInSeconds): self
    {
        $this->connectTimeout = $connectTimeoutInSeconds;

        return $this;
    }

    public function requestTimeout(int $requestTimeoutInSeconds): self
    {
        $this->requestTimeout = $requestTimeoutInSeconds;

        return $this;
    }

    public function basicAuth(string $username, string $password): self
    {
        $this->authToken = null;
        $this->basicAuthUsername = $username;
        $this->basicAuthPassword = $password;

        return $this;
    }

    public function token(string $token, string $type = 'Bearer'): self
    {
        $this->basicAuthUsername = null;
        $this->basicAuthPassword = null;
        $this->authToken = $token;
        $this->authTokenType = $type;

        return $this;
    }

    public function withoutVerifying(): self
    {
        $this->verifySsl = false;

        return $this;
    }

    public function proxy(string $proxy): self
    {
        $this->proxy = $proxy;

        return $this;
    }

    public function cookies(array $cookies, string $domain): self
    {
        $this->cookies = $cookies;
        $this->cookieDomain = $domain;

        return $this;
    }

    /**
     * Also send the credentials to these hosts. By default they only go to the
     * hosts that internalOnly() would crawl.
     *
     * @param  array<int, string>  $hosts
     */
    public function sendCredentialsToHosts(array $hosts): self
    {
        $this->credentialHosts = array_merge(
            $this->credentialHosts,
            array_map(strtolower(...), $hosts),
        );

        return $this;
    }

    public function queryParameters(array $parameters): self
    {
        $this->queryParameters = array_merge($this->queryParameters, $parameters);

        return $this;
    }

    public function middleware(callable $middleware, string $name = ''): self
    {
        $this->middlewares[] = [$middleware, $name];

        return $this;
    }

    public function retry(int $times = 2, int $delayInMs = 500): self
    {
        $this->retryTimes = $times;
        $this->retryDelayMs = $delayInMs;

        return $this;
    }

    public function stream(): self
    {
        $this->streamResponses = true;

        return $this;
    }

    public function getUserAgent(): string
    {
        return $this->userAgent ?? static::DEFAULT_USER_AGENT;
    }

    protected function buildClient(): Client
    {
        $options = $this->clientOptions;

        $options[RequestOptions::HEADERS] = $options[RequestOptions::HEADERS] ?? [];

        // A user agent is no secret, so every host receives it, also one set with headers()
        foreach ($this->extraHeaders as $name => $value) {
            if (strcasecmp($name, 'User-Agent') === 0) {
                $options[RequestOptions::HEADERS]['User-Agent'] = $value;
            }
        }

        if ($this->userAgent !== null) {
            $options[RequestOptions::HEADERS]['User-Agent'] = $this->userAgent;
        }

        if ($this->connectTimeout !== null) {
            $options[RequestOptions::CONNECT_TIMEOUT] = $this->connectTimeout;
        }

        if ($this->requestTimeout !== null) {
            $options[RequestOptions::TIMEOUT] = $this->requestTimeout;
        }

        if ($this->verifySsl === false) {
            $options[RequestOptions::VERIFY] = false;
        }

        if ($this->proxy !== null) {
            $options[RequestOptions::PROXY] = $this->proxy;
        }

        if ($this->cookies !== null) {
            $cookieJar = CookieJar::fromArray(
                $this->cookies,
                $this->cookieDomain,
            );
            $cookies = iterator_to_array($cookieJar);

            // Like the other credentials, the cookies of an https crawl are not sent over http
            if (strtolower((string) parse_url($this->baseUrl, PHP_URL_SCHEME)) === 'https') {
                foreach ($cookies as $cookie) {
                    $cookie->setSecure(true);
                }
            }

            $options[RequestOptions::COOKIES] = new LimitedCookieJar(cookieArray: $cookies);
        } elseif (($options[RequestOptions::COOKIES] ?? null) === true) {
            $options[RequestOptions::COOKIES] = new LimitedCookieJar;
        }

        if ($this->streamResponses) {
            $options[RequestOptions::STREAM] = true;
        }

        $throttle = $this->throttle;
        $options[RequestOptions::ON_STATS] = function (TransferStats $stats) use ($throttle) {
            if ($throttle !== null) {
                $throttle->recordResponseTime($stats->getTransferTime());
            }
        };

        $allowRedirects = $options[RequestOptions::ALLOW_REDIRECTS] ?? true;

        // Guzzle follows redirects on its own, so every redirect target is
        // checked against the crawl scope before it is requested.
        if ($allowRedirects === true || (is_array($allowRedirects) && $allowRedirects !== [])) {
            $allowRedirects = is_array($allowRedirects) ? $allowRedirects : [];
            $onRedirect = $allowRedirects['on_redirect'] ?? null;

            $allowRedirects['on_redirect'] = function (RequestInterface $request, ResponseInterface $response, UriInterface $uri) use ($onRedirect): void {
                $this->guardRedirect($request, $response, $uri);

                if ($onRedirect !== null) {
                    $onRedirect($request, $response, $uri);
                }
            };

            $options[RequestOptions::ALLOW_REDIRECTS] = $allowRedirects;
        }

        $existingHandler = $options['handler'] ?? null;

        // Clone a stack supplied by the caller, so that the retry and
        // custom middleware pushed below stay with this crawl instead of
        // piling up on a stack that other crawlers or clients may share.
        $stack = $existingHandler instanceof HandlerStack
            ? clone $existingHandler
            : HandlerStack::create($existingHandler);

        if ($this->fakes !== null) {
            $stack = HandlerStack::create(new FakeHandler($this->fakes));
            $options[RequestOptions::HTTP_ERRORS] = false;
        } else {
            // A remote server can send Guzzle's redirect history headers itself.
            // Strip them from every response before the redirect middleware
            // adds its own entries, so the history only lists redirects that
            // were really followed. Removing first avoids stacking it when a
            // handler stack is reused for another crawl.
            $stack->remove('strip_redirect_history');
            $stack->push($this->createStripRedirectHistoryMiddleware(), 'strip_redirect_history');
        }

        // Pushed below the redirect middleware, so every hop of a redirect is
        // checked again before credentials are added to it.
        $stack->push(Middleware::mapRequest($this->addCredentials(...)), 'credentials');

        if ($this->retryTimes > 0) {
            $stack->push($this->createRetryMiddleware(), 'retry');
        }

        foreach ($this->middlewares as [$middleware, $name]) {
            $stack->push($middleware, $name);
        }

        $stack->push($this->createResponseSizeLimitMiddleware(), 'response_size_limit');

        // Guzzle restarts the timeout for every redirect hop and retry. One
        // deadline for all of them keeps a chain of slow redirects from
        // holding a URL for a multiple of the request timeout.
        $timeout = (float) ($options[RequestOptions::TIMEOUT] ?? 0);

        if ($timeout > 0) {
            $budget = $timeout * ($this->retryTimes + 1);

            $stack->unshift(fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler, $budget) {
                $options['crawler_deadline'] ??= microtime(true) + $budget;

                return $handler($request, $options);
            }, 'request_deadline');

            $stack->push(fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler, $timeout) {
                $remaining = ($options['crawler_deadline'] ?? INF) - microtime(true);

                if ($remaining <= 0) {
                    return Create::rejectionFor(new RequestException('The request timeout was used up by its redirects and retries', $request));
                }

                $options[RequestOptions::TIMEOUT] = min($options[RequestOptions::TIMEOUT] ?? $timeout, $remaining);

                return $handler($request, $options);
            }, 'request_timeout');
        }

        $options['handler'] = $stack;

        $this->client = new Client($options);

        return $this->client;
    }

    protected function guardRedirect(RequestInterface $request, ResponseInterface $response, UriInterface $uri): void
    {
        if (strlen((string) $uri) > $this->maximumUrlLength) {
            throw new RequestException("Redirect was not followed because its URL is longer than {$this->maximumUrlLength} bytes", $request);
        }

        $url = (string) $uri->withFragment('');

        if (! $this->isInCrawlScope($url)) {
            throw new BadResponseException("Redirect to `{$url}` is not allowed by the crawl scope", $request, $response);
        }
    }

    protected function createStripRedirectHistoryMiddleware(): callable
    {
        return Middleware::mapResponse(
            fn (ResponseInterface $response): ResponseInterface => $response
                ->withoutHeader(RedirectMiddleware::HISTORY_HEADER)
                ->withoutHeader(RedirectMiddleware::STATUS_HISTORY_HEADER),
        );
    }

    /**
     * Extra headers, authentication and query parameters are meant for the
     * crawled site only. They are added to each request, including every
     * redirect hop, whose URL belongs to that site, so a linked or redirected
     * host never receives them. An https crawl does not send them over http.
     */
    protected function addCredentials(RequestInterface $request): RequestInterface
    {
        $uri = $request->getUri();

        if (! $this->mayReceiveCredentials($uri)) {
            return $request;
        }

        foreach ($this->extraHeaders as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($this->authToken !== null) {
            $request = $request->withHeader('Authorization', trim($this->authTokenType.' '.$this->authToken));
        }

        if ($this->basicAuthUsername !== null) {
            $request = $request->withHeader(
                'Authorization',
                'Basic '.base64_encode($this->basicAuthUsername.':'.$this->basicAuthPassword),
            );
        }

        if (! empty($this->queryParameters)) {
            $request = $request->withUri(Uri::withQueryValues($uri, $this->queryParameters));
        }

        return $request;
    }

    protected function mayReceiveCredentials(UriInterface $uri): bool
    {
        $baseScheme = strtolower((string) parse_url($this->baseUrl, PHP_URL_SCHEME));

        if ($baseScheme === 'https' && $uri->getScheme() !== 'https') {
            return false;
        }

        if (in_array(strtolower($uri->getHost()), $this->credentialHosts, true)) {
            return true;
        }

        $site = new CrawlInternalUrls($this->baseUrl, $this->matchWww, $this->includeSubdomains);

        return $site->shouldCrawl((string) $uri);
    }

    protected function createResponseSizeLimitMiddleware(): callable
    {
        return fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler) {
            if (isset($options[RequestOptions::SINK])) {
                return $handler($request, $options);
            }

            // A streamed response would go to Guzzle's stream handler, where the
            // request timeout stops at the headers and a slow server can hold the
            // body for as long as it likes. Downloading into the sink below keeps
            // the timeout on the whole response, and memory at most the limit.
            $options[RequestOptions::STREAM] = false;

            // A buffered response is stored in full, decoded, before the crawler
            // reads its first byte. This sink refuses data beyond the maximum
            // response size, which makes the handler end the transfer. A request
            // can bring its own limit, like the one of robots.txt.
            $ownLimit = $options['crawler_maximum_response_size'] ?? null;
            $limit = max(0, $ownLimit ?? $this->getMaximumResponseSize());

            $buffer = Utils::streamFor(fopen('php://temp', 'r+'));
            $sink = FnStream::decorate($buffer, [
                'write' => function (string $data) use ($buffer, &$limit): int {
                    return $buffer->write(substr($data, 0, max(0, $limit - (int) $buffer->getSize())));
                },
            ]);
            $options[RequestOptions::SINK] = $sink;

            // The body of a page that allowedMimeTypes() excludes is never read,
            // so it is not downloaded either.
            $onHeaders = $options[RequestOptions::ON_HEADERS] ?? null;
            $options[RequestOptions::ON_HEADERS] = function (ResponseInterface $response) use ($onHeaders, $ownLimit, &$limit): void {
                if ($ownLimit === null && ! $this->isMimeTypeAllowedToParse($response->getHeaderLine('Content-Type'))) {
                    $limit = 0;
                }

                if ($onHeaders !== null) {
                    $onHeaders($response);
                }
            };

            return $handler($request, $options)->then(null, function (mixed $reason) use ($buffer, &$limit) {
                // Guzzle 8 removed getResponse() from the base RequestException.
                $response = $reason instanceof RequestException && method_exists($reason, 'getResponse')
                    ? $reason->getResponse()
                    : null;

                if ($response === null || $buffer->getSize() < $limit) {
                    return Create::rejectionFor($reason);
                }

                // The handler reports the full sink as a failed write. The crawler
                // never reads past the limit, so what was buffered is the
                // response it would have seen anyway.
                $buffer->rewind();

                return $response->withBody($buffer);
            });
        };
    }

    protected function createRetryMiddleware(): callable
    {
        $delayMs = $this->retryDelayMs;
        $maxRetries = $this->retryTimes;

        return Middleware::retry(
            function (int $retries, RequestInterface $request, ?ResponseInterface $response = null, ?Exception $exception = null) use ($maxRetries): bool {
                if ($retries >= $maxRetries) {
                    return false;
                }

                // Guzzle 8 reclassifies read/operation timeouts as
                // NetworkTimeoutException/NetworkException, which are not
                // ConnectException subclasses. NetworkExceptionInterface covers
                // the whole network-failure family in both Guzzle 7 and 8.
                if ($exception instanceof ConnectException || $exception instanceof NetworkExceptionInterface) {
                    return true;
                }

                if ($response !== null && $response->getStatusCode() >= 500) {
                    return true;
                }

                return false;
            },
            function (int $retries) use ($delayMs): int {
                return $delayMs * ($retries + 1);
            },
        );
    }
}
