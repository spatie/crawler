---
title: Configuring requests
weight: 4
---

## User agent

By default, the crawler identifies itself as `*`. You can set a custom user agent using the `userAgent` method.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->userAgent('MyBot/1.0')
    ->start();
```

The user agent is also used when checking `robots.txt` rules, so make sure it matches any user agent specific rules you want to respect.

## Extra headers

You can add extra headers to the requests for the crawled site using the `headers` method. Like the other [credentials](#which-hosts-receive-credentials), they are not sent to other hosts.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->headers([
        'Accept-Language' => 'en-US',
        'X-Custom-Header' => 'value',
    ])
    ->start();
```

The headers will be merged with the default headers. You can call `headers` multiple times. Each call will merge the new headers with the previously set ones. A `User-Agent` set this way is no secret, so it is sent to every host.

## Timeouts

By default, the crawler uses a 10 second timeout for both connecting and receiving a response. You can change these values using the `connectTimeout` and `requestTimeout` methods. Both accept a value in seconds.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->connectTimeout(5)
    ->requestTimeout(30)
    ->start();
```

The `connectTimeout` method sets the maximum number of seconds to wait while trying to connect to the server. The `requestTimeout` method sets the maximum number of seconds to wait for the entire request (including the response) to complete. That limit covers all redirects of a URL together. With `retry`, each attempt gets the full timeout, and all attempts and redirects of a URL together get the timeout once per attempt.

## Authentication

When crawling sites that require authentication, you can use the `basicAuth` or `token` methods.

The `basicAuth` method configures HTTP Basic authentication for the requests to the crawled site.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->basicAuth('username', 'password')
    ->start();
```

The `token` method sets an `Authorization` header. It defaults to the `Bearer` type.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->token('your-api-token')
    ->start();
```

You can pass a second argument to change the token type.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->token('your-api-token', 'Token')
    ->start();
```

### Which hosts receive credentials

The values of `headers`, `basicAuth`, `token` and `queryParameters` are only sent to the crawled site: the host of the start URL, plus the hosts that `matchWww()` and `includeSubdomains()` add. Pages on other hosts, whether a link or a redirect leads there, are requested without them. When the start URL uses `https`, they are not sent over plain `http` either, and the cookies passed to `cookies` are only sent over `https`.

If your credentials are also meant for other hosts, name them with `sendCredentialsToHosts`.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->token('your-api-token')
    ->sendCredentialsToHosts(['api.example.com', 'cdn.example.com'])
    ->start();
```

Credentials in a link found on a crawled page (`https://user:password@example.com/page`) are not used. The link is crawled without them, unless the page it was found on was requested with the same credentials, as happens when the start URL contains them.

## SSL verification

When crawling sites with self-signed or invalid SSL certificates (for example, a staging environment), you can disable certificate verification using the `withoutVerifying` method.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://staging.example.com')
    ->withoutVerifying()
    ->start();
```

You should only use this for trusted environments. In production, always keep SSL verification enabled.

## Proxy

You can route all crawler requests through a proxy server using the `proxy` method.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->proxy('http://proxy-server:8080')
    ->start();
```

This accepts any proxy string supported by Guzzle, including authenticated proxies.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->proxy('http://username:password@proxy-server:8080')
    ->start();
```

## Cookies

You can send cookies with every request using the `cookies` method. This is useful when you need to crawl a site that requires a session cookie or other cookie based authentication.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->cookies(['session_id' => 'abc123', 'token' => 'xyz'], 'example.com')
    ->start();
```

The first argument is an array of cookie names and values. The second argument is the domain the cookies belong to.

Cookies that are set by the crawled sites are kept for the duration of the crawl, in a cookie jar that is shared by all hosts. To keep a site from filling it up, responses can store at most 50 cookies per domain and 3,000 cookies in total. Only the first 50 `Set-Cookie` headers of a response are used, and cookies larger than 4,096 bytes are ignored. Like a browser, the jar refuses a cookie that a site sets for a public suffix, such as `Domain=com` or `Domain=co.uk`, so one site cannot plant cookies for all others. If you need different behaviour, pass your own cookie jar using the `cookies` [client option](#custom-guzzle-client-options).

## Query parameters

You can append query parameters to the requests for the crawled site using the `queryParameters` method. This is useful for passing API keys or other parameters that need to be present on every request to that site. They are added to the query string a URL already has.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->queryParameters(['api_key' => 'your-key'])
    ->start();
```

You can call `queryParameters` multiple times. Each call will merge the new parameters with the previously set ones.

## Retrying failed requests

Some servers occasionally return 5xx errors or drop connections. You can configure the crawler to automatically retry failed requests using the `retry` method.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->retry(times: 2, delayInMs: 500)
    ->start();
```

The first argument is the maximum number of retries per request. The second argument is the base delay between retries in milliseconds. The delay increases linearly with each attempt (500ms, 1000ms, 1500ms, ...).

A request will be retried when it results in a connection error or a 5xx response status code.

## Guzzle middleware

You can add custom [Guzzle middleware](https://docs.guzzlephp.org/en/stable/handlers-and-middleware.html) to the underlying HTTP client using the `middleware` method. This lets you hook into the request/response lifecycle for logging, caching, modifying headers, or any other purpose.

```php
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->middleware(Middleware::mapRequest(function (RequestInterface $request) {
        return $request->withHeader('X-Custom-Header', 'value');
    }), 'add-custom-header')
    ->start();
```

The first argument is a callable that follows Guzzle's middleware signature. The optional second argument is a name for the middleware, which can be useful for debugging.

You can call `middleware` multiple times to add multiple middlewares. They will be pushed onto the handler stack in the order they are added.

```php
use GuzzleHttp\Middleware;
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->middleware($loggingMiddleware, 'logging')
    ->middleware($cachingMiddleware, 'caching')
    ->start();
```

## Custom Guzzle client options

The second argument to `Crawler::create()` accepts an array of [Guzzle request options](https://docs.guzzlephp.org/en/stable/request-options.html). These are merged with the crawler's defaults, so you only need to specify the options you want to change.

```php
use GuzzleHttp\RequestOptions;
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com', [
    RequestOptions::STREAM => true,
    RequestOptions::TIMEOUT => 30,
])->start();
```

The defaults are:

```php
[
    RequestOptions::COOKIES => true,
    RequestOptions::CONNECT_TIMEOUT => 10,
    RequestOptions::TIMEOUT => 10,
    RequestOptions::ALLOW_REDIRECTS => ['track_redirects' => true],
    RequestOptions::HEADERS => ['User-Agent' => '*'],
]
```

To explicitly remove a default option, set it to `null`:

```php
Crawler::create('https://example.com', [
    RequestOptions::COOKIES => null, // removes the default COOKIES option entirely
])->start();
```

## Redirects

By default, the crawler follows redirects and tracks the redirect chain. This means that when a URL redirects to another location, the crawler will follow the redirect and use the final URL as the base for extracting links.

A redirect is only followed when its target is within the crawl scope, just like a link to that URL would be: it must match an `alwaysCrawl()` pattern, or pass your crawl profile (for example `internalOnly()`) and not match a `neverCrawl()` pattern. A redirect that leaves the scope is not requested. The redirecting URL is reported to `onFailed` / `crawlFailed` instead. If your site redirects between `example.com` and `www.example.com`, combine `internalOnly()` with `matchWww()`.

If you need to disable redirect following, you can pass custom client options:

```php
use GuzzleHttp\RequestOptions;
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com', [
    RequestOptions::ALLOW_REDIRECTS => false,
])->start();
```

## Streaming responses

For sites with large responses, you can enable streaming to reduce memory usage. Every response body, streamed or not, is downloaded into a temporary stream that stops at the [maximum response size](/docs/crawler/v9/configuring-the-crawler/handling-responses), and the `requestTimeout` covers the whole response, so a slow server cannot hold a streamed response open. Bodies of responses that `allowedMimeTypes` excludes are not downloaded.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->stream()
    ->start();
```
