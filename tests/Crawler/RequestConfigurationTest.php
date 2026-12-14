<?php

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\RequestInterface;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\CrawlResponse;
use Spatie\Crawler\LimitedCookieJar;

it('can disable ssl verification', function () {
    $crawler = Crawler::create('https://example.com')
        ->withoutVerifying();

    $config = getClientConfig($crawler);

    expect($config[RequestOptions::VERIFY])->toBeFalse();
});

it('can set a proxy', function () {
    $crawler = Crawler::create('https://example.com')
        ->proxy('http://proxy:8080');

    $config = getClientConfig($crawler);

    expect($config[RequestOptions::PROXY])->toBe('http://proxy:8080');
});

it('can set cookies', function () {
    $crawler = Crawler::create('https://example.com')
        ->cookies(['session' => 'abc123'], 'example.com');

    $config = getClientConfig($crawler);

    expect($config[RequestOptions::COOKIES])->toBeInstanceOf(CookieJar::class);
    expect($config[RequestOptions::COOKIES]->getCookieByName('session')->getValue())->toBe('abc123');
});

it('limits the cookies that responses can store', function () {
    $config = getClientConfig(Crawler::create('https://example.com'));

    expect($config[RequestOptions::COOKIES])->toBeInstanceOf(LimitedCookieJar::class);

    $config = getClientConfig(Crawler::create('https://example.com')->cookies(['session' => 'abc123'], 'example.com'));

    expect($config[RequestOptions::COOKIES])->toBeInstanceOf(LimitedCookieJar::class);
});

it('does not replace a custom cookie jar', function () {
    $cookieJar = new CookieJar;

    $config = getClientConfig(Crawler::create('https://example.com', [RequestOptions::COOKIES => $cookieJar]));

    expect($config[RequestOptions::COOKIES])->toBe($cookieJar);

    $config = getClientConfig(Crawler::create('https://example.com', [RequestOptions::COOKIES => false]));

    expect($config[RequestOptions::COOKIES])->toBeFalse();
});

it('limits the cookies that are stored during a crawl', function () {
    $setCookieHeaders = fn (string $page) => array_map(fn (int $number) => "{$page}{$number}=value", range(1, 20));

    $crawler = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => CrawlResponse::fake(
                '<a href="/page1">1</a><a href="/page2">2</a><a href="/page3">3</a>',
                headers: ['Content-Type' => 'text/html', 'Set-Cookie' => $setCookieHeaders('home')],
            ),
            'https://example.com/page1' => CrawlResponse::fake('Page 1', headers: ['Set-Cookie' => $setCookieHeaders('first')]),
            'https://example.com/page2' => CrawlResponse::fake('Page 2', headers: ['Set-Cookie' => $setCookieHeaders('second')]),
            'https://example.com/page3' => CrawlResponse::fake('Page 3', headers: ['Set-Cookie' => $setCookieHeaders('third')]),
        ]);

    $crawler->start();

    $cookieJar = invade($crawler)->client->getConfig(RequestOptions::COOKIES);

    expect($cookieJar)->toHaveCount(50);
    expect($cookieJar->getCookieByName('home1'))->not->toBeNull();
});

it('can combine multiple request configuration methods', function () {
    $crawler = Crawler::create('https://example.com')
        ->withoutVerifying()
        ->proxy('http://proxy:8080');

    $config = getClientConfig($crawler);

    expect($config[RequestOptions::VERIFY])->toBeFalse();
    expect($config[RequestOptions::PROXY])->toBe('http://proxy:8080');
});

it('can enable streaming responses', function () {
    $crawler = Crawler::create('https://example.com')
        ->stream();

    $config = getClientConfig($crawler);

    expect($config[RequestOptions::STREAM])->toBeTrue();
});

it('does not enable streaming by default', function () {
    $crawler = Crawler::create('https://example.com');

    $config = getClientConfig($crawler);

    expect($config)->not->toHaveKey(RequestOptions::STREAM);
});

it('follows redirects and tracks them by default', function () {
    $crawler = Crawler::create('https://example.com');

    $config = getClientConfig($crawler);

    expect($config[RequestOptions::ALLOW_REDIRECTS])->toMatchArray(['track_redirects' => true]);
});

it('merges custom client options with defaults', function () {
    $crawler = Crawler::create('https://example.com', [
        RequestOptions::STREAM => true,
    ]);

    $config = getClientConfig($crawler);

    // Custom option is set
    expect($config[RequestOptions::STREAM])->toBeTrue();

    // Defaults are preserved
    expect($config[RequestOptions::CONNECT_TIMEOUT])->toBe(10);
    expect($config[RequestOptions::TIMEOUT])->toBe(10);
    expect($config[RequestOptions::ALLOW_REDIRECTS])->toMatchArray(['track_redirects' => true]);
});

it('can override a default client option', function () {
    $crawler = Crawler::create('https://example.com', [
        RequestOptions::TIMEOUT => 30,
    ]);

    $config = getClientConfig($crawler);

    expect($config[RequestOptions::TIMEOUT])->toBe(30);
    expect($config[RequestOptions::CONNECT_TIMEOUT])->toBe(10);
});

it('can remove a default client option with null', function () {
    $crawler = Crawler::create('https://example.com', [
        RequestOptions::CONNECT_TIMEOUT => null,
    ]);

    $config = getClientConfig($crawler);

    expect($config)->not->toHaveKey(RequestOptions::CONNECT_TIMEOUT);
    expect($config[RequestOptions::TIMEOUT])->toBe(10);
});

it('does not leak middleware into other crawlers that share a handler stack', function () {
    $mockHandler = new MockHandler([
        new Response(200, [], 'Tenant A'),
        new Response(200, [], 'Tenant B'),
    ]);

    $stack = HandlerStack::create($mockHandler);

    Crawler::create('https://tenant-a.example', ['handler' => $stack])
        ->ignoreRobots()
        ->middleware(Middleware::mapRequest(
            fn (RequestInterface $request) => $request->withHeader('X-Api-Key', 'tenant-a-secret')
        ), 'api-key')
        ->start();

    expect($mockHandler->getLastRequest()->getHeader('X-Api-Key'))->toBe(['tenant-a-secret']);

    Crawler::create('https://tenant-b.example', ['handler' => $stack])
        ->ignoreRobots()
        ->start();

    expect((string) $mockHandler->getLastRequest()->getUri())->toBe('https://tenant-b.example/');
    expect($mockHandler->getLastRequest()->hasHeader('X-Api-Key'))->toBeFalse();
});

it('does not pile up retry middleware on a shared handler stack', function () {
    $mockHandler = new MockHandler(array_fill(0, 6, new Response(500)));

    $stack = HandlerStack::create($mockHandler);

    foreach (range(1, 2) as $attempt) {
        Crawler::create('https://example.com', ['handler' => $stack])
            ->ignoreRobots()
            ->retry(1, 0)
            ->start();
    }

    // Each crawl sends the request once and retries it once.
    expect($mockHandler->count())->toBe(2);
});

function getClientConfig(Crawler $crawler): array
{
    $buildClient = new ReflectionMethod($crawler, 'buildClient');
    $client = $buildClient->invoke($crawler);

    return $client->getConfig();
}

it('keeps the default redirect settings when the client enables redirects', function () {
    $handler = new MockHandler([
        new Response(302, ['Location' => 'https://example.com/new-page']),
        new Response(200, ['Content-Type' => 'text/html'], 'New page'),
    ]);

    $crawler = Crawler::create('https://example.com', [
        'handler' => $handler,
        RequestOptions::ALLOW_REDIRECTS => true,
    ]);

    $buildClient = new ReflectionMethod($crawler, 'buildClient');
    $response = $buildClient->invoke($crawler)->get('https://example.com/');

    expect($response->getStatusCode())->toBe(200);
    expect((string) $handler->getLastRequest()->getUri())->toBe('https://example.com/new-page');
});

it('does not follow redirects when the client disables them', function (mixed $allowRedirects) {
    $crawler = Crawler::create('https://example.com', [
        RequestOptions::ALLOW_REDIRECTS => $allowRedirects,
    ]);

    $config = getClientConfig($crawler);

    expect($config[RequestOptions::ALLOW_REDIRECTS])->toBe($allowRedirects);
})->with([
    'false' => [false],
    'empty array' => [[]],
]);

/** @return array<string, RequestInterface> the requests that were sent, by URL without query */
function sentRequests(Crawler $crawler): array
{
    $history = new ArrayObject;

    $crawler->ignoreRobots()->middleware(Middleware::history($history))->start();

    $requests = [];

    foreach ($history as $transaction) {
        $uri = $transaction['request']->getUri();
        $requests[(string) $uri->withQuery('')] = $transaction['request'];
    }

    return $requests;
}

it('sends credentials to the crawled site only', function () {
    $requests = sentRequests(Crawler::create('https://example.com')
        ->fake([
            'https://example.com/?api_key=xyz&lang=en' => '<a href="/page?id=1">Page</a><a href="https://other.com/">Other</a>',
        ])
        ->token('my-token')
        ->headers(['X-Api-Key' => 'secret'])
        ->queryParameters(['api_key' => 'xyz', 'lang' => 'en']));

    $page = $requests['https://example.com/page'];
    expect($page->getHeaderLine('Authorization'))->toBe('Bearer my-token');
    expect($page->getHeaderLine('X-Api-Key'))->toBe('secret');
    expect($page->getUri()->getQuery())->toBe('id=1&api_key=xyz&lang=en');

    $other = $requests['https://other.com/'];
    expect($other->hasHeader('Authorization'))->toBeFalse();
    expect($other->hasHeader('X-Api-Key'))->toBeFalse();
    expect($other->getUri()->getQuery())->toBe('');
});

it('can set basic auth credentials or a token with a custom type', function (Closure $configure, string $authorization) {
    $requests = sentRequests($configure(Crawler::create('https://example.com')->fake(['https://example.com' => 'Home'])));

    expect($requests['https://example.com/']->getHeaderLine('Authorization'))->toBe($authorization);
})->with([
    'basic auth' => [fn (Crawler $crawler) => $crawler->basicAuth('user', 'secret'), 'Basic '.base64_encode('user:secret')],
    'token' => [fn (Crawler $crawler) => $crawler->token('my-token', 'Token'), 'Token my-token'],
]);

it('does not send credentials to another host through a redirect', function () {
    $handler = new MockHandler([
        new Response(302, ['Location' => 'https://other.com/landing']),
        new Response(200, ['Content-Type' => 'text/html'], 'Other'),
    ]);

    $requests = sentRequests(Crawler::create('https://example.com/out', ['handler' => $handler])
        ->basicAuth('user', 'secret')
        ->headers(['X-Api-Key' => 'secret']));

    expect($requests['https://example.com/out']->getHeaderLine('X-Api-Key'))->toBe('secret');
    expect($requests['https://other.com/landing']->hasHeader('X-Api-Key'))->toBeFalse();
    expect($requests['https://other.com/landing']->hasHeader('Authorization'))->toBeFalse();
});

it('does not send the credentials of an https crawl over http', function () {
    $requests = sentRequests(Crawler::create('https://example.com')
        ->fake(['https://example.com' => '<a href="http://example.com/plain">Plain</a>'])
        ->token('my-token')
        ->headers(['X-Api-Key' => 'secret']));

    expect($requests['https://example.com/']->getHeaderLine('Authorization'))->toBe('Bearer my-token');
    expect($requests['http://example.com/plain']->hasHeader('Authorization'))->toBeFalse();
    expect($requests['http://example.com/plain']->hasHeader('X-Api-Key'))->toBeFalse();
});

it('marks the cookies of an https crawl as secure', function () {
    $crawler = Crawler::create('https://example.com')->cookies(['session' => 'abc'], 'example.com');

    $cookie = getClientConfig($crawler)[RequestOptions::COOKIES]->getCookieByName('session');

    expect($cookie->getSecure())->toBeTrue();
});

it('sends credentials to the hosts that matchWww and sendCredentialsToHosts allow', function () {
    $requests = sentRequests(Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<a href="https://www.example.com/">www</a><a href="https://API.example.org/">api</a><a href="https://other.com/">other</a>',
        ])
        ->matchWww()
        ->sendCredentialsToHosts(['api.example.org'])
        ->token('my-token'));

    expect($requests['https://www.example.com/']->getHeaderLine('Authorization'))->toBe('Bearer my-token');
    expect($requests['https://api.example.org/']->getHeaderLine('Authorization'))->toBe('Bearer my-token');
    expect($requests['https://other.com/']->hasHeader('Authorization'))->toBeFalse();
});

it('sends a user agent set with headers to every host', function () {
    $requests = sentRequests(Crawler::create('https://example.com')
        ->fake(['https://example.com' => '<a href="https://other.com/">Other</a>'])
        ->headers(['User-Agent' => 'MyBot']));

    expect($requests['https://other.com/']->getHeaderLine('User-Agent'))->toBe('MyBot');
});
