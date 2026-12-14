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
use GuzzleHttp\RedirectMiddleware;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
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

        if ($this->userAgent !== null) {
            $options[RequestOptions::HEADERS]['User-Agent'] = $this->userAgent;
        }

        if (! empty($this->extraHeaders)) {
            $options[RequestOptions::HEADERS] = array_merge(
                $options[RequestOptions::HEADERS],
                $this->extraHeaders,
            );
        }

        if ($this->connectTimeout !== null) {
            $options[RequestOptions::CONNECT_TIMEOUT] = $this->connectTimeout;
        }

        if ($this->requestTimeout !== null) {
            $options[RequestOptions::TIMEOUT] = $this->requestTimeout;
        }

        if ($this->basicAuthUsername !== null) {
            $options[RequestOptions::AUTH] = [
                $this->basicAuthUsername,
                $this->basicAuthPassword,
            ];
        }

        if ($this->authToken !== null) {
            $options[RequestOptions::HEADERS] = $options[RequestOptions::HEADERS] ?? [];
            $options[RequestOptions::HEADERS]['Authorization'] = trim($this->authTokenType.' '.$this->authToken);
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
            $options[RequestOptions::COOKIES] = new LimitedCookieJar(cookieArray: iterator_to_array($cookieJar));
        } elseif (($options[RequestOptions::COOKIES] ?? null) === true) {
            $options[RequestOptions::COOKIES] = new LimitedCookieJar;
        }

        if (! empty($this->queryParameters)) {
            $options[RequestOptions::QUERY] = $this->queryParameters;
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

        if ($this->retryTimes > 0) {
            $stack->push($this->createRetryMiddleware(), 'retry');
        }

        foreach ($this->middlewares as [$middleware, $name]) {
            $stack->push($middleware, $name);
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
