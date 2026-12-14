<?php

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\JavaScriptRenderers\CloudflareRenderer;

function cloudflareRendererReturning(string ...$bodies): CloudflareRenderer
{
    $responses = array_map(fn (string $body) => new Response(200, [], $body), $bodies);

    $client = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);

    return new CloudflareRenderer('https://renderer.test/render', $client);
}

it('returns the content field of the response', function () {
    $renderer = cloudflareRendererReturning('{"content":"<a href=\"/page\">Page 😀<\/a>"}');

    expect($renderer->getRenderedHtml('https://example.com'))->toBe('<a href="/page">Page 😀</a>');
});

it('throws when the response cannot be decoded', function (string $body) {
    cloudflareRendererReturning($body)->getRenderedHtml('https://example.com');
})->with([
    'not json' => ['<html>Bad Gateway</html>'],
    'truncated json' => ['{"content":"<a href=\"/page\">Pa'],
    'lone surrogate' => ['{"content":"a\ud83d b"}'],
])->throws(JsonException::class);

it('reports a page as failed when the response cannot be decoded', function () {
    $crawled = [];
    $failed = [];

    Crawler::create('https://example.com')
        ->fake(['https://example.com' => '<html><body>No JS</body></html>'])
        ->ignoreRobots()
        ->executeJavaScript(cloudflareRendererReturning('<html>Bad Gateway</html>'))
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->onFailed(function (string $url) use (&$failed) {
            $failed[] = $url;
        })
        ->start();

    expect($crawled)->toBeEmpty();
    expect($failed)->toBe(['https://example.com/']);
});
