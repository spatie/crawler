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
use Spatie\Crawler\JavaScriptRenderers\ReportsFinalUrl;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Client;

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

it('renders the same uri that was requested', function () {
    $renderer = new class implements JavaScriptRenderer
    {
        /** @var array<int, string> */
        public array $renderedUrls = [];

        public function getRenderedHtml(string $url): string
        {
            $this->renderedUrls[] = $url;

            return str_ends_with($url, '/topic')
                ? '<html><body>Topic</body></html>'
                : '<html><body><a href="https://other.test\\@example.com/topic">Topic</a></body></html>';
        }
    };

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body>No JS</body></html>',
            'https://other.test%5C@example.com/topic' => '<html><body>Topic</body></html>',
        ])
        ->ignoreRobots()
        ->internalOnly()
        ->executeJavaScript($renderer)
        ->start();

    // A browser reads `\` as `/`, so the raw link would be loaded from other.test.
    // Links found on a page are requested without userinfo.
    expect($renderer->renderedUrls)->toBe([
        'https://example.com/',
        'https://example.com/topic',
    ]);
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

it('does not render a redirect that was not followed', function () {
    $renderer = new class implements JavaScriptRenderer
    {
        /** @var array<int, string> */
        public array $renderedUrls = [];

        public function getRenderedHtml(string $url): string
        {
            $this->renderedUrls[] = $url;

            // A browser follows the redirect and returns the page it ends up on.
            return str_ends_with($url, '/out')
                ? '<html><body><a href="/other-site-link">Other site</a></body></html>'
                : '<html><body><a href="/out">Out</a></body></html>';
        }
    };

    // Guzzle's MockHandler is used instead of fake(), because the fake
    // handler resolves redirects itself.
    $handler = new MockHandler([
        new Response(200, ['Content-Type' => 'text/html'], '<html><body>No JS</body></html>'),
        new Response(302, ['Content-Type' => 'text/html', 'Location' => 'https://other.com/page'], '<html><body>Redirecting</body></html>'),
    ]);

    $crawled = [];

    Crawler::create('https://example.com', ['handler' => $handler, RequestOptions::ALLOW_REDIRECTS => false])
        ->ignoreRobots()
        ->internalOnly()
        ->executeJavaScript($renderer)
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$crawled) {
            $crawled[$url] = [$response->status(), $response->body()];
        })
        ->start();

    expect($renderer->renderedUrls)->toBe(['https://example.com/']);
    expect($crawled)->toBe([
        'https://example.com/' => [200, '<html><body><a href="/out">Out</a></body></html>'],
        'https://example.com/out' => [302, '<html><body>Redirecting</body></html>'],
    ]);
});

it('limits the rendered html to the maximum response size', function () {
    $renderer = new class implements JavaScriptRenderer
    {
        public function getRenderedHtml(string $url): string
        {
            return str_repeat('a', 100).'<a href="/beyond-the-limit">Link</a>';
        }
    };

    $bodies = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => '<html><body>No JS</body></html>',
            'https://example.com/beyond-the-limit' => '<html></html>',
        ])
        ->ignoreRobots()
        ->maxResponseSizeInBytes(100)
        ->executeJavaScript($renderer)
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$bodies) {
            $bodies[$url] = $response->body();
        })
        ->start();

    expect($bodies)->toBe(['https://example.com/' => str_repeat('a', 100)]);
});

it('can render html using the cloudflare renderer', function () {
    $client = new Client(['handler' => new MockHandler([
        new Response(200, [], json_encode(['content' => '<html>Rendered</html>'])),
    ])]);

    $renderer = new CloudflareRenderer('https://example.com/render', $client);

    expect($renderer->getRenderedHtml('https://example.com'))->toBe('<html>Rendered</html>');
});

it('does not decode cloudflare responses that exceed the maximum response size', function () {
    $json = json_encode(['content' => str_repeat('a', 100)]);

    $client = new Client(['handler' => new MockHandler([
        new Response(200, [], $json),
        new Response(200, [], $json),
    ])]);

    $renderer = new CloudflareRenderer('https://example.com/render', $client, strlen($json));
    expect($renderer->getRenderedHtml('https://example.com'))->toBe(str_repeat('a', 100));

    $renderer = new CloudflareRenderer('https://example.com/render', $client, strlen($json) - 1);
    expect(fn () => $renderer->getRenderedHtml('https://example.com'))->toThrow(RuntimeException::class);
});

function rendererEndingAt(string $finalUrl, string $html): ReportsFinalUrl
{
    return new class($finalUrl, $html) implements ReportsFinalUrl
    {
        public function __construct(protected string $finalUrl, protected string $html) {}

        public function getRenderedHtml(string $url): string
        {
            return $this->html;
        }

        public function getFinalUrl(): ?string
        {
            return $this->finalUrl;
        }
    };
}

it('fails a page whose rendering ended outside the crawl scope', function () {
    $crawled = [];
    $failed = [];

    Crawler::create('https://example.com')
        ->fake(['https://example.com' => '<html><body>No JS</body></html>'])
        ->ignoreRobots()
        ->internalOnly()
        ->executeJavaScript(rendererEndingAt('http://127.0.0.1:8080/admin', '<a href="/users/reset?token=secret">Reset</a>'))
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->onFailed(function (string $url, RequestException $exception) use (&$failed) {
            $failed[$url] = $exception->getMessage();
        })
        ->start();

    expect($crawled)->toBeEmpty();
    expect($failed)->toBe(['https://example.com/' => 'Rendering ended outside of the crawl scope at `http://127.0.0.1:8080/admin`']);
});

it('resolves links on a rendered page against the url the rendering ended at', function () {
    $found = [];

    Crawler::create('https://Example.com/start')
        ->fake(['https://example.com/start' => '<html><body>No JS</body></html>'])
        ->ignoreRobots()
        ->internalOnly()
        ->depth(1)
        ->executeJavaScript(rendererEndingAt('https://example.com/docs/intro#top', '<a href="next">Next</a>'))
        ->onWillCrawl(function (string $url) use (&$found) {
            $found[] = $url;
        })
        ->start();

    expect($found)->toBe(['https://Example.com/start', 'https://example.com/docs/next']);
});
