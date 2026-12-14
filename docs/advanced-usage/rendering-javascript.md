---
title: JavaScript rendering
weight: 1
---

By default, the crawler will not execute JavaScript. You can enable JavaScript rendering using the `executeJavaScript` method.

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->executeJavaScript()
    ->start();
```

When called without arguments, the crawler will use `BrowsershotRenderer` which requires [spatie/browsershot](https://github.com/spatie/browsershot) to be installed. If Browsershot is not installed, an exception will be thrown.

Redirect responses are never rendered. When you have [disabled redirects](/docs/crawler/v9/configuring-the-crawler/configuring-requests#redirects) in the Guzzle client options, a browser would still follow them, so the crawler reports the redirect response as it was received.

## Configuring Browsershot

To customize Browsershot, pass a configured instance to `BrowsershotRenderer`:

```php
use Spatie\Browsershot\Browsershot;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\JavaScriptRenderers\BrowsershotRenderer;

$browsershot = (new Browsershot())
    ->noSandbox()
    ->waitUntilNetworkIdle();

Crawler::create('https://example.com')
    ->executeJavaScript(new BrowsershotRenderer($browsershot))
    ->start();
```

## Using Cloudflare Browser Rendering

The `CloudflareRenderer` uses a Cloudflare Browser Rendering endpoint to render JavaScript. It sends a POST request with the URL and expects a JSON response containing a `content` field with the rendered HTML.

When the response cannot be decoded as JSON, the URL is reported through your `crawlFailed` callback or observer instead of being treated as an empty page.

```php
use Spatie\Crawler\Crawler;
use Spatie\Crawler\JavaScriptRenderers\CloudflareRenderer;

Crawler::create('https://example.com')
    ->executeJavaScript(new CloudflareRenderer('https://your-worker.your-domain.workers.dev/render'))
    ->start();
```

By default, the renderer waits up to 30 seconds for the endpoint to respond. When the endpoint times out or responds with an error, the URL is reported as failed and the crawl continues.

You can also pass a custom Guzzle client to the renderer. It replaces the default client, so make sure to give it a timeout:

```php
use GuzzleHttp\Client;
use Spatie\Crawler\JavaScriptRenderers\CloudflareRenderer;

$renderer = new CloudflareRenderer(
    'https://your-worker.your-domain.workers.dev/render',
    new Client(['timeout' => 30]),
);
```

The HTML returned by any renderer is cut off at the crawler's [maximum response size](/docs/crawler/v9/configuring-the-crawler/handling-responses), just like any other response. To keep memory usage low, the `CloudflareRenderer` will also not read more than 12 MB from the endpoint, and reports the URL as failed when the JSON response is larger. That default leaves room for JSON escaping around the crawler's default maximum of 2 MB. If you raise the crawler's maximum response size, pass a matching limit in bytes as the third argument:

```php
$renderer = new CloudflareRenderer(
    'https://your-worker.your-domain.workers.dev/render',
    new Client(['timeout' => 30]),
    1024 * 1024 * 30,
);
```

## Custom renderers

You can create your own JavaScript renderer by implementing the `JavaScriptRenderer` interface:

```php
use Spatie\Crawler\JavaScriptRenderers\JavaScriptRenderer;

class MyRenderer implements JavaScriptRenderer
{
    public function getRenderedHtml(string $url): string
    {
        // return the rendered HTML for the given URL
    }
}
```

Then pass it to the crawler:

```php
use Spatie\Crawler\Crawler;

Crawler::create('https://example.com')
    ->executeJavaScript(new MyRenderer())
    ->start();
```

When a renderer throws while rendering a page, the crawler reports that URL to `crawlFailed` (the thrown exception is available through `getPrevious()`) and continues with the rest of the crawl.

## Disabling JavaScript execution

If you've enabled JavaScript rendering but want to disable it later in a chain:

```php
use Spatie\Crawler\Crawler;

$crawler = Crawler::create('https://example.com')
    ->executeJavaScript();

$crawler->doNotExecuteJavaScript();
```

## Where rendering ends up

The renderer loads each page on its own, so a redirect or a script can take it to another page than the one the crawler requested. The built-in renderers report the URL their rendering ended at. When that URL is outside the crawl scope, for example on another host while you use `internalOnly()`, the page is reported through your `crawlFailed` callback or observer instead of being crawled. Links on a rendered page are resolved against that URL.

Your own renderer can do the same by implementing `Spatie\Crawler\JavaScriptRenderers\ReportsFinalUrl`, which adds a `getFinalUrl()` method next to `getRenderedHtml()`. The `CloudflareRenderer` reads the final URL from a `url` field in the endpoint's JSON response, when the endpoint sends one.

