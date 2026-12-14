<?php

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Spatie\Crawler\Crawler;

function createRedirectingCrawler(string $location, ArrayObject $history, array $clientOptions = []): Crawler
{
    $handler = new MockHandler([
        new Response(302, ['Location' => $location]),
        new Response(200, ['Content-Type' => 'text/html'], 'Redirect target'),
    ]);

    return Crawler::create('https://example.com/out', ['handler' => $handler, ...$clientOptions])
        ->ignoreRobots()
        ->middleware(Middleware::history($history));
}

function requestedUrls(ArrayObject $history): array
{
    return array_map(fn (array $transaction) => (string) $transaction['request']->getUri(), $history->getArrayCopy());
}

it('does not follow a redirect that leaves the crawl scope', function () {
    $history = new ArrayObject;
    $failed = [];

    $urls = createRedirectingCrawler('https://other.example.org/page', $history)
        ->internalOnly()
        ->headers(['X-Api-Key' => 'secret'])
        ->onFailed(function (string $url, RequestException $exception) use (&$failed) {
            $failed[$url] = $exception->getMessage();
        })
        ->foundUrls();

    expect(requestedUrls($history))->toBe(['https://example.com/out']);
    expect($failed)->toBe([
        'https://example.com/out' => 'Redirect to `https://other.example.org/page` is not allowed by the crawl scope',
    ]);
    expect($urls)->toHaveCount(1);
    expect($urls[0]->url)->toBe('https://example.com/out');
    expect($urls[0]->status)->toBe(302);
});

it('follows a redirect that stays within the crawl scope', function () {
    $history = new ArrayObject;

    $urls = createRedirectingCrawler('/page', $history)
        ->internalOnly()
        ->foundUrls();

    expect(requestedUrls($history))->toBe(['https://example.com/out', 'https://example.com/page']);
    expect($urls[0]->status)->toBe(200);
});

it('follows a same-host redirect when the start url host has upper-case letters', function () {
    $history = new ArrayObject;

    $handler = new MockHandler([
        new Response(302, ['Location' => '/page']),
        new Response(200, ['Content-Type' => 'text/html'], 'Redirect target'),
    ]);

    $urls = Crawler::create('https://Example.COM/out', ['handler' => $handler])
        ->ignoreRobots()
        ->middleware(Middleware::history($history))
        ->internalOnly()
        ->foundUrls();

    expect(requestedUrls($history))->toBe(['https://example.com/out', 'https://example.com/page']);
    expect($urls[0]->status)->toBe(200);
});

it('follows a redirect to another host when no crawl scope is configured', function () {
    $history = new ArrayObject;

    $urls = createRedirectingCrawler('https://other.example.org/page', $history)->foundUrls();

    expect(requestedUrls($history))->toBe(['https://example.com/out', 'https://other.example.org/page']);
    expect($urls[0]->status)->toBe(200);
});

it('does not follow a redirect that the crawl profile rejects', function () {
    $history = new ArrayObject;

    $urls = createRedirectingCrawler('/private/page', $history)
        ->shouldCrawl(fn (string $url) => ! str_contains($url, '/private/'))
        ->foundUrls();

    expect(requestedUrls($history))->toBe(['https://example.com/out']);
    expect($urls[0]->status)->toBe(302);
});

it('does not follow a redirect to a url matching neverCrawl patterns', function () {
    $history = new ArrayObject;

    $urls = createRedirectingCrawler('/admin#top', $history)
        ->neverCrawl(['*/admin'])
        ->foundUrls();

    expect(requestedUrls($history))->toBe(['https://example.com/out']);
    expect($urls[0]->status)->toBe(302);
});

it('follows a redirect out of the crawl scope to a url matching alwaysCrawl patterns', function () {
    $history = new ArrayObject;

    $urls = createRedirectingCrawler('https://cdn.example.org/file', $history)
        ->internalOnly()
        ->alwaysCrawl(['https://cdn.example.org/*'])
        ->foundUrls();

    expect(requestedUrls($history))->toBe(['https://example.com/out', 'https://cdn.example.org/file']);
    expect($urls[0]->status)->toBe(200);
});

it('does not follow a robots.txt redirect that leaves the crawl scope', function () {
    $history = new ArrayObject;

    createRedirectingCrawler('https://other.example.org/robots.txt', $history)
        ->internalOnly()
        ->respectRobots()
        ->start();

    expect(requestedUrls($history))->toBe(['https://example.com/robots.txt', 'https://example.com/out']);
});

it('still calls a custom on_redirect callback', function () {
    $redirectedTo = [];

    createRedirectingCrawler('/page', new ArrayObject, [
        RequestOptions::ALLOW_REDIRECTS => [
            'on_redirect' => function (RequestInterface $request, ResponseInterface $response, UriInterface $uri) use (&$redirectedTo) {
                $redirectedTo[] = (string) $uri;
            },
        ],
    ])
        ->internalOnly()
        ->start();

    expect($redirectedTo)->toBe(['https://example.com/page']);
});

it('checks redirects against the crawl scope when allow_redirects is not an array', function (?bool $allowRedirects) {
    $history = new ArrayObject;

    createRedirectingCrawler('https://other.example.org/page', $history, [RequestOptions::ALLOW_REDIRECTS => $allowRedirects])
        ->internalOnly()
        ->start();

    expect(requestedUrls($history))->toBe(['https://example.com/out']);
})->with([
    'true' => [true],
    'removed with null' => [null],
]);

it('does not start following redirects when they are disabled', function (bool|array $allowRedirects) {
    $history = new ArrayObject;

    $urls = createRedirectingCrawler('/page', $history, [RequestOptions::ALLOW_REDIRECTS => $allowRedirects])->foundUrls();

    expect(requestedUrls($history))->toBe(['https://example.com/out']);
    expect($urls[0]->status)->toBe(302);
})->with([
    'false' => [false],
    'an empty array' => [[]],
]);
