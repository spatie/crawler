<?php

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\CrawlResponse;
use Spatie\Crawler\Exceptions\MissingJavaScriptRenderer;
use Spatie\Crawler\JavaScriptRenderers\CloudflareRenderer;
use Spatie\Crawler\JavaScriptRenderers\JavaScriptRenderer;

it('can use a custom javascript renderer', function () {
    $renderer = new class implements JavaScriptRenderer
    {
        public function getRenderedHtml(string $url): string
        {
            return '<html><body><a href="/js-page">JS Page</a></body></html>';
        }
    };

    $crawled = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body>No JS</body></html>',
            'https://example.com/js-page' => '<html><body>JS rendered page</body></html>',
        ])
        ->ignoreRobots()
        ->executeJavaScript($renderer)
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toContain('https://example.com/');
    expect($crawled)->toContain('https://example.com/js-page');
});

it('throws MissingJavaScriptRenderer when browsershot is not installed', function () {
    Crawler::create('https://example.com')->executeJavaScript();
})->throws(MissingJavaScriptRenderer::class);

it('can disable javascript execution', function () {
    $crawler = Crawler::create('https://example.com');

    $renderer = new class implements JavaScriptRenderer
    {
        public function getRenderedHtml(string $url): string
        {
            return '<html></html>';
        }
    };

    $crawler->executeJavaScript($renderer);
    expect($crawler->mayExecuteJavascript())->toBeTrue();

    $crawler->doNotExecuteJavaScript();
    expect($crawler->mayExecuteJavascript())->toBeFalse();
});

it('reports a page that fails to render as failed and continues crawling', function (Throwable $thrown) {
    $renderer = new class($thrown) implements JavaScriptRenderer
    {
        public function __construct(protected Throwable $thrown) {}

        public function getRenderedHtml(string $url): string
        {
            if ($url === 'https://example.com/broken') {
                throw $this->thrown;
            }

            return $url === 'https://example.com/'
                ? '<html><body><a href="/broken">Broken</a><a href="/working">Working</a></body></html>'
                : '<html><body>Rendered</body></html>';
        }
    };

    $crawled = [];
    $failed = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body>No JS</body></html>',
            'https://example.com/broken' => '<html><body>Broken</body></html>',
            'https://example.com/working' => '<html><body>Working</body></html>',
        ])
        ->ignoreRobots()
        ->executeJavaScript($renderer)
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->onFailed(function (string $url, RequestException $exception) use (&$failed) {
            $failed[$url] = $exception;
        })
        ->start();

    expect($crawled)->toBe(['https://example.com/', 'https://example.com/working']);
    expect($failed)->toHaveKeys(['https://example.com/broken']);
    expect($failed['https://example.com/broken']->getPrevious())->toBe($thrown);
})->with([
    'guzzle client exception' => [fn () => new ClientException('422 Unprocessable Entity', new Request('POST', 'https://renderer.test/render'), new Response(422))],
    'guzzle connect exception' => [fn () => new ConnectException('Operation timed out', new Request('POST', 'https://renderer.test/render'))],
    'runtime exception' => [fn () => new RuntimeException('The process exceeded the timeout')],
    'type error' => [fn () => new TypeError('Return value must be of type string, array returned')],
]);

it('uses timeouts for the default cloudflare renderer client', function () {
    $renderer = new CloudflareRenderer('https://renderer.test/render');

    $config = invade($renderer)->client->getConfig();

    expect($config[RequestOptions::CONNECT_TIMEOUT])->toBe(10);
    expect($config[RequestOptions::TIMEOUT])->toBe(30);
});
