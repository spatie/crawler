<?php

use GuzzleHttp\Psr7\Response;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\CrawlResponse;
use Spatie\Crawler\JavaScriptRenderers\JavaScriptRenderer;
use Spatie\Crawler\UrlParsers\LinkUrlParser;

/*
 * A forum topic in which everything a member wrote is escaped. In ISO-2022-JP
 * the first reply's subject (`ESC $ B`) swallows the markup up to its text
 * (`ESC ( B`), which turns the second reply's subject into a `href`.
 */
function topicWithEscapedMemberText(string $head): string
{
    return '<html><head>'.$head.'</head><body>'
        .'<a href="/rules">rules</a>'
        ."<p><a title=\"\x1b\$B\" href=\"/reply/1\">#1</a> \x1b(B</p>"
        .'<p><a title=" href=https://evil.test/ x=" href="/reply/2">#2</a> hello</p>'
        .'</body></html>';
}

function extractedUrls(string $html, ?string $charset = null): array
{
    return array_map(
        fn ($extractedUrl) => $extractedUrl->url,
        (new LinkUrlParser)->withContentType($charset === null ? null : "text/html; charset={$charset}")->extractUrls($html, 'https://example.com/'),
    );
}

const GENUINE_TOPIC_URLS = [
    'https://example.com/rules',
    'https://example.com/reply/1',
    'https://example.com/reply/2',
];

it('does not take the charset from text inside a meta tag', function (string $head) {
    expect(extractedUrls(topicWithEscapedMemberText($head)))->toBe(GENUINE_TOPIC_URLS);
})->with([
    'og:title' => ['<meta property="og:title" content="charset=iso-2022-jp">'],
    'description before the charset' => ['<meta name="description" content="about charset=iso-2022-jp"><meta charset="utf-8">'],
    'content without http-equiv' => ['<meta name="note" content="text/html; charset=iso-2022-jp">'],
]);

it('uses the charset that a meta element declares', function (string $meta) {
    $html = mb_convert_encoding('<html><head>'.$meta.'</head><body><a href="/page">日本語ソ</a></body></html>', 'SJIS', 'UTF-8');

    $urls = (new LinkUrlParser)->extractUrls($html, 'https://example.com/');

    expect($urls[0]->linkText)->toBe('日本語ソ');
})->with([
    'charset' => ['<meta charset="Shift_JIS">'],
    'http-equiv' => ['<meta http-equiv="Content-Type" content="text/html; charset=Shift_JIS">'],
    'after an unknown charset' => ['<meta charset="unknown"><meta content="text/html; charset=Shift_JIS" http-equiv="content-type">'],
    'beyond the first kilobyte' => ['<!-- '.str_repeat('-', 2000).' --><meta charset="Shift_JIS">'],
]);

it('falls back to ISO-8859-1 when html without a charset is not UTF-8', function () {
    $urls = (new LinkUrlParser)->extractUrls("<html><body><a href=\"/page\">caf\xe9</a></body></html>", 'https://example.com/');

    expect($urls[0]->linkText)->toBe('café');
});

it('reads html with a byte order mark as UTF-8', function () {
    $html = "\xEF\xBB\xBF".'<html><head><meta charset="iso-8859-1"></head><body><a href="/page">café</a></body></html>';

    $urls = (new LinkUrlParser)->withContentType('text/html; charset=iso-8859-1')->extractUrls($html, 'https://example.com/');

    expect($urls[0]->linkText)->toBe('café');
});

it('prefers the given charset over the one of a meta element', function () {
    // "Привет" in windows-1251
    $html = "<html><head><meta charset=\"iso-8859-1\"></head><body><a href=\"/page\">\xcf\xf0\xe8\xe2\xe5\xf2</a></body></html>";

    $urls = (new LinkUrlParser)->withContentType('text/html; charset=windows-1251')->extractUrls($html, 'https://example.com/');
    expect($urls[0]->linkText)->toBe('Привет');

    $urls = (new LinkUrlParser)->withContentType('text/html; charset=unknown')->extractUrls($html, 'https://example.com/');
    expect($urls[0]->linkText)->toBe('Ïðèâåò');
});

it('decodes a page with the charset of the content type header', function () {
    // In ISO-2022-JP these are eight kanji. Read as UTF-8, their bytes are a link.
    $html = "<html><body><a href=\"/page\">page</a><p>\x1b\$B0<a/href=added>0\x1b(B</p></body></html>";

    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => CrawlResponse::fake($html, headers: ['Content-Type' => 'text/html; charset=ISO-2022-JP']),
            'https://example.com/page' => '<html><body>Page</body></html>',
        ])
        ->ignoreRobots()
        ->foundUrls();

    expect(array_map(fn ($crawledUrl) => $crawledUrl->url, $urls))->toBe([
        'https://example.com/',
        'https://example.com/page',
    ]);
});

it('does not let text on a page override the charset of the content type header', function () {
    $hrefs = [];

    $urls = Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => CrawlResponse::fake(
                topicWithEscapedMemberText('<meta property="og:title" content="charset=iso-2022-jp">'),
                headers: ['Content-Type' => 'text/html; charset=utf-8'],
            ),
        ])
        ->ignoreRobots()
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$hrefs) {
            if ($url === 'https://example.com/') {
                $hrefs = $response->dom()->filter('a')->extract(['href']);
            }
        })
        ->foundUrls();

    expect($hrefs)->toBe(['/rules', '/reply/1', '/reply/2']);
    expect(array_map(fn ($crawledUrl) => $crawledUrl->url, $urls))->toBe(['https://example.com/', ...GENUINE_TOPIC_URLS]);
});

it('reads rendered html as UTF-8', function (string $contentType) {
    $renderer = new class implements JavaScriptRenderer
    {
        public function getRenderedHtml(string $url): string
        {
            // A browser keeps the meta element of the page it rendered
            return '<html><head><meta charset="Shift_JIS"></head><body><a href="/page">日本語</a></body></html>';
        }
    };

    $texts = [];
    $linkTexts = [];

    Crawler::create('https://example.com')
        ->fake([
            'https://example.com' => CrawlResponse::fake('<html><body>No JS</body></html>', headers: ['Content-Type' => $contentType]),
            'https://example.com/page' => '<html><body>No JS</body></html>',
        ])
        ->ignoreRobots()
        ->executeJavaScript($renderer)
        ->onCrawled(function (string $url, CrawlResponse $response) use (&$texts, &$linkTexts) {
            $texts[$url] = $response->dom()->filter('a')->text();
            $linkTexts[$url] = $response->linkText();
        })
        ->start();

    expect($texts)->toBe(['https://example.com/' => '日本語', 'https://example.com/page' => '日本語']);
    expect($linkTexts)->toBe(['https://example.com/' => null, 'https://example.com/page' => '日本語']);
})->with([
    'text/html',
    'text/html; charset=ISO-2022-JP',
]);

it('creates the dom of a response with the charset of its content type header', function () {
    $html = topicWithEscapedMemberText('<meta property="og:title" content="charset=iso-2022-jp">');

    $response = new CrawlResponse(new Response(200, ['Content-Type' => 'text/html; charset="utf-8"'], $html));
    expect($response->dom()->filter('a')->extract(['href']))->toBe(['/rules', '/reply/1', '/reply/2']);

    $response = new CrawlResponse(new Response(200, [], $html));
    expect($response->dom()->filter('a')->extract(['href']))->toBe(['/rules', '/reply/1', '/reply/2']);

    $response = new CrawlResponse(new Response(200, ['Content-Type' => 'text/html; charset=windows-1251'], "<html><body><h1>\xcf\xf0\xe8\xe2\xe5\xf2</h1></body></html>"));
    expect($response->dom()->filter('h1')->text())->toBe('Привет');
});
