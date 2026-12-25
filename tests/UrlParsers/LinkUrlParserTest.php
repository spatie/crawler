<?php

use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use Spatie\Crawler\Enums\ResourceType;
use Spatie\Crawler\UrlParsers\LinkUrlParser;

it('marks urls with control characters as malformed', function () {
    $parser = new LinkUrlParser;

    $html = "<html><body><a href=\"https://example.com/path\ttrap\">bad link</a><a href=\"https://example.com/normal\">normal</a></body></html>";
    $urls = $parser->extractUrls($html, 'https://example.com');

    $malformed = array_values(array_filter($urls, fn ($u) => $u->isMalformed()));
    expect($malformed)->not->toBeEmpty();
    expect($malformed[0]->malformedReason)->toBe('URL contains control characters');

    $normalUrls = array_values(array_filter($urls, fn ($u) => ! $u->isMalformed()));
    expect($normalUrls)->not->toBeEmpty();
    expect($normalUrls[0]->url)->toContain('example.com/normal');
});

it('marks urls with vertical tab as malformed', function () {
    $parser = new LinkUrlParser;

    $html = "<html><body><a href=\"https://example.com/path\x0binject\">bad</a></body></html>";
    $urls = $parser->extractUrls($html, 'https://example.com');

    $malformed = array_values(array_filter($urls, fn ($u) => $u->isMalformed()));
    expect($malformed)->not->toBeEmpty();
    expect($malformed[0]->malformedReason)->toBe('URL contains control characters');
});

it('marks urls that cannot be turned into a request as malformed', function (string $href) {
    $parser = new LinkUrlParser;

    // The reason is psr7's own message, whose wording differs between its versions
    try {
        new Uri($href);
    } catch (InvalidArgumentException $exception) {
        $reason = $exception->getMessage();
    }

    $html = '<html><body><a href="'.$href.'">bad link</a><a href="https://example.com/normal">normal</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    $malformed = array_values(array_filter($urls, fn ($u) => $u->isMalformed()));
    expect($malformed)->toHaveCount(1);
    expect($malformed[0]->url)->toBe($href);
    expect($malformed[0]->linkText)->toBe('bad link');
    expect($malformed[0]->malformedReason)->toBe($reason);

    $normalUrls = array_values(array_filter($urls, fn ($u) => ! $u->isMalformed()));
    expect($normalUrls)->toHaveCount(1);
    expect($normalUrls[0]->url)->toBe('https://example.com/normal');
})->with([
    'port with a sign' => ['https://example.com:+443/path'],
    'space in the host' => ['https://exa mple.com/path'],
]);

it('does not mark links with other schemes as malformed', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="mailto:in fo@exa mple.com">mail</a><a href="ftp://exa mple.com/">ftp</a></body></html>';

    expect($parser->extractUrls($html, 'https://example.com'))->toBeEmpty();
});

it('extracts links with an uppercase scheme', function () {
    $urls = (new LinkUrlParser)->extractUrls('<a href="HTTPS://example.com/page">Page</a><a href="Http://example.com/other">Other</a>', 'https://example.com');

    expect(array_column($urls, 'url'))->toBe(['HTTPS://example.com/page', 'Http://example.com/other']);
});

it('rejects nofollow links whatever the case of the rel attribute', function (string $rel) {
    $html = '<a rel="'.$rel.'" href="/page">Page</a><a href="/other">Other</a>';

    $urls = (new LinkUrlParser)->extractUrls($html, 'https://example.com');
    expect(array_column($urls, 'url'))->toBe(['https://example.com/other']);

    $urls = (new LinkUrlParser(rejectNofollowLinks: false))->extractUrls($html, 'https://example.com');
    expect(array_column($urls, 'url'))->toBe(['https://example.com/page', 'https://example.com/other']);
})->with(['nofollow', 'NOFOLLOW', 'noopener NoFollow']);

it('normalizes dot segments in extracted urls', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="https://example.com/a/b/../c">link</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls)->not->toBeEmpty();
    expect($urls[0]->url)->toBe('https://example.com/a/c');
});

it('normalizes current directory dot segments', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="https://example.com/a/./b/./c">link</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls)->not->toBeEmpty();
    expect($urls[0]->url)->toBe('https://example.com/a/b/c');
});

it('normalizes multiple parent dot segments', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="https://example.com/a/b/c/../../d">link</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls)->not->toBeEmpty();
    expect($urls[0]->url)->toBe('https://example.com/a/d');
});

it('keeps the trailing slash when a dot segment ends the path', function (string $href, string $expected) {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="'.$href.'">link</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls)->not->toBeEmpty();
    expect($urls[0]->url)->toBe($expected);
})->with([
    ['https://example.com/a/b/..', 'https://example.com/a/'],
    ['https://example.com/a/b/.', 'https://example.com/a/b/'],
    ['https://example.com/a/..', 'https://example.com/'],
    ['https://example.com/a/b/../?page=2', 'https://example.com/a/?page=2'],
    ['//example.com/a/b/..', 'https://example.com/a/'],
    ['https://example.com/..', 'https://example.com/'],
    ['https://example.com/a//.', 'https://example.com/a//'],
    ['https://example.com/a/../../b/.?next=/../#section', 'https://example.com/b/?next=/../'],
    ['https://user:pass@example.com:8443/a/b/..?page=2#section', 'https://user:pass@example.com:8443/a/?page=2'],
]);

it('preserves userinfo when normalizing dot segments', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="https://user:pass@example.com/a/b/../c">link</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls)->not->toBeEmpty();
    expect($urls[0]->url)->toBe('https://user:pass@example.com/a/c');
});

it('leaves urls without dot segments unchanged', function (string $href) {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="'.$href.'">link</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls)->toHaveCount(1);
    expect($urls[0]->url)->toBe($href);
})->with([
    'https://example.com/a/b/c',
    'https://example.com',
    'https://example.com/',
    'https://example.com/a/',
    'https://example.com/a//b/',
    'https://example.com/a.html?',
    'https://user:pass@Example.com:8443/.hidden/a.../b.html?next=/../',
    'https://example.com/%2e/%2E%2e/a',
]);

it('does not split a multibyte character when truncating long link text', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="https://example.com/page">a'.str_repeat('é', 2000).'</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect(mb_check_encoding($urls[0]->linkText, 'UTF-8'))->toBeTrue();
    expect(strlen($urls[0]->linkText))->toBeLessThanOrEqual(4000);
});

it('limits the total size of the urls extracted from a page with a long base url', function () {
    $parser = new LinkUrlParser;

    $html = '<html><head><base href="/'.str_repeat('a', 10_000).'/"></head><body>';
    foreach (range(1, 1500) as $i) {
        $html .= "<a href=\"{$i}\">link {$i}</a>";
    }
    $html .= '</body></html>';

    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls)->not->toBeEmpty();
    expect($urls[0]->url)->toBe('https://example.com/'.str_repeat('a', 10_000).'/1');
    expect(count($urls))->toBeLessThan(1500);
    expect(array_sum(array_map(fn ($u) => strlen($u->url), $urls)))->toBeLessThan(1024 * 1024 * 9);
});

it('limits the total size of the urls extracted from a page with a long url', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body>';
    foreach (range(1, 1500) as $i) {
        $html .= "<a href=\"{$i}\">link {$i}</a>";
    }
    $html .= '</body></html>';

    $urls = $parser->extractUrls($html, 'https://example.com/'.str_repeat('a', 10_000).'/');

    expect($urls)->not->toBeEmpty();
    expect(count($urls))->toBeLessThan(1500);
    expect(array_sum(array_map(fn ($u) => strlen($u->url), $urls)))->toBeLessThan(1024 * 1024 * 9);
});

it('limits the total size of the resource urls extracted from a page with a long base url', function () {
    $parser = new LinkUrlParser(resourceTypes: [ResourceType::Link, ResourceType::Image]);

    $html = '<html><head><base href="/'.str_repeat('a', 10_000).'/"></head><body>';
    foreach (range(1, 750) as $i) {
        $html .= "<a href=\"{$i}\">link {$i}</a><img src=\"{$i}.jpg\">";
    }
    $html .= '</body></html>';

    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls)->not->toBeEmpty();
    expect(count($urls))->toBeLessThan(1500);
    expect(array_sum(array_map(fn ($u) => strlen($u->url), $urls)))->toBeLessThan(1024 * 1024 * 9);
});

it('extracts all urls from a page with many relative links', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body>';
    foreach (range(1, 5000) as $i) {
        $html .= "<a href=\"{$i}\">link {$i}</a>";
    }
    $html .= '</body></html>';

    $urls = $parser->extractUrls($html, 'https://example.com/'.str_repeat('a', 100).'/');

    expect($urls)->toHaveCount(5000);
});

it('applies the url size limit to each page separately', function () {
    $parser = new LinkUrlParser;

    $html = '<html><head><base href="/'.str_repeat('a', 10_000).'/"></head><body>';
    foreach (range(1, 1500) as $i) {
        $html .= "<a href=\"{$i}\">link {$i}</a>";
    }
    $html .= '</body></html>';

    $parser->extractUrls($html, 'https://example.com');

    $urls = $parser->extractUrls('<html><body><a href="/page">link</a></body></html>', 'https://example.com');

    expect($urls)->toHaveCount(1);
    expect($urls[0]->url)->toBe('https://example.com/page');
});

it('collects the text of all descendants of a link', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="https://example.com/page">Hello <b>big <i>world</i></b><!-- comment --> &amp; more</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls[0]->linkText)->toBe('Hello big world & more');
});

it('keeps the text of child elements and cdata in xml link text', function () {
    $parser = new LinkUrlParser;

    $xml = '<?xml version="1.0"?><root><a href="https://example.com/page">one <b>two</b> <![CDATA[<cdata>]]></a></root>';
    $urls = $parser->extractUrls($xml, 'https://example.com');

    expect($urls[0]->linkText)->toBe('one two <cdata>');
});

it('does not repeat the text of a nested link in the links around it', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="https://example.com/card"><object><a href="https://example.com/tag">Tag</a></object> Card title</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls)->toHaveCount(2);
    expect($urls[0]->linkText)->toBe(' Card title');
    expect($urls[1]->linkText)->toBe('Tag');
});

it('keeps the text of deeply nested links only once', function () {
    $parser = new LinkUrlParser;

    $links = '';
    foreach (range(1, 500) as $i) {
        $links .= "<a href=\"https://example.com/{$i}\">";
    }

    $html = '<html><body><svg>'.$links.str_repeat('lorem ', 700).'</svg></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    $totalLinkTextLength = array_sum(array_map(fn ($url) => strlen($url->linkText ?? ''), $urls));

    expect($urls)->toHaveCount(500);
    expect($totalLinkTextLength)->toBe(4000);
});

it('limits the link text of malformed links', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="https://exa mple.com/">'.str_repeat('lorem ', 700).'</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls[0]->isMalformed())->toBeTrue();
    expect(strlen($urls[0]->linkText))->toBe(4000);
});

it('extracts the urls of the different elements of a resource type in document order', function (ResourceType $resourceType, string $html, array $expectedUrls) {
    $parser = new LinkUrlParser(resourceTypes: [$resourceType]);

    $urls = $parser->extractUrls("<html><head></head><body>{$html}</body></html>", 'https://example.com');

    expect(array_map(fn ($url) => $url->url, $urls))->toBe($expectedUrls);
})->with([
    'links' => [
        ResourceType::Link,
        '<link rel="prev" href="/1"><a href="/2">two</a><link hreflang="en" href="/3"><link rel="stylesheet" href="/style.css"><a href="/4">four</a><link rel="next" hreflang="en" href="/5">',
        ['https://example.com/1', 'https://example.com/2', 'https://example.com/3', 'https://example.com/4', 'https://example.com/5'],
    ],
    'scripts' => [
        ResourceType::Script,
        '<link rel="modulepreload" href="/1.js"><script src="/2.js"></script><script>inline()</script><link rel="modulepreload" href="/3.js">',
        ['https://example.com/1.js', 'https://example.com/2.js', 'https://example.com/3.js'],
    ],
    'stylesheets' => [
        ResourceType::Stylesheet,
        '<link as="style" href="/1.css"><link rel="stylesheet" type="text/css" href="/2.css"><link rel="next" href="/next"><link type="text/css" href="/3.css"><link rel="stylesheet" href="/4.css">',
        ['https://example.com/1.css', 'https://example.com/2.css', 'https://example.com/3.css', 'https://example.com/4.css'],
    ],
    'open graph images' => [
        ResourceType::OpenGraphImage,
        '<meta property="twitter:image" content="/1.png"><meta property="og:title" content="Title"><meta property="og:image" content="/2.png">',
        ['https://example.com/1.png', 'https://example.com/2.png'],
    ],
]);

it('only extracts open graph images from og:image and twitter:image meta tags', function () {
    $parser = new LinkUrlParser(resourceTypes: [ResourceType::OpenGraphImage]);

    $html = '<html><head>'
        .'<meta property="og:title" content="/title.jpg">'
        .'<meta property="og:image" content="/og.jpg">'
        .'<meta name="twitter:image" content="/name.jpg">'
        .'<meta property="twitter:image" content="/twitter.jpg">'
        .'<meta property="og:image:width" content="/width.jpg">'
        .'</head><body></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect(array_map(fn ($u) => $u->url, $urls))->toBe([
        'https://example.com/og.jpg',
        'https://example.com/twitter.jpg',
    ]);
});

it('does not search the namespaces of an xml page when extracting open graph images', function () {
    $parser = new LinkUrlParser(resourceTypes: [ResourceType::OpenGraphImage]);

    $namespaces = implode(' ', array_map(fn (int $i) => "xmlns:n{$i}=\"u\"", range(1, 1000)));
    $xml = '<?xml version="1.0"?><html '.$namespaces.'>'
        .'<meta property="og:image" content="/og.jpg"/>'
        .str_repeat('<b/>', 1000)
        .'</html>';

    $start = microtime(true);
    $urls = $parser->extractUrls($xml, 'https://example.com');
    $elapsed = microtime(true) - $start;

    expect($urls)->toHaveCount(1);
    expect($urls[0]->url)->toBe('https://example.com/og.jpg');

    // Takes several seconds when every element is searched for the "og" and "twitter" prefixes
    expect($elapsed)->toBeLessThan(1.0);
});

it('extracts urls with colliding array key hashes as fast as other urls', function () {
    $extractUrls = function (array $urls) {
        $links = implode('', array_map(fn (string $url) => "<a href=\"{$url}\">link</a>", $urls));
        $startedAt = microtime(true);

        $extractedUrls = (new LinkUrlParser)->extractUrls("<html><body>{$links}</body></html>", 'https://example.com');

        return [count($extractedUrls), microtime(true) - $startedAt];
    };

    [$count, $seconds] = $extractUrls(urlsWithArrayKeyHashes(30_000, colliding: false));
    [$collidingCount, $collidingSeconds] = $extractUrls(urlsWithArrayKeyHashes(30_000, colliding: true));

    expect($count)->toBe(30_000);
    expect($collidingCount)->toBe(30_000);
    expect($collidingSeconds)->toBeLessThan($seconds * 5);
});

it('extracts links from an xhtml page with a doctype', function () {
    $html = '<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd">
<html xmlns="http://www.w3.org/1999/xhtml"><body><a href="/link1">Link 1</a></body></html>';

    $urls = (new LinkUrlParser)->extractUrls($html, 'https://example.com');

    expect($urls)->toHaveCount(1);
    expect($urls[0]->url)->toBe('https://example.com/link1');
});

it('does not parse an xml page that has an internal dtd subset', function () {
    $html = '<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE html [<!ENTITY path "link1">]>
<html><body><a href="/&path;">Link 1</a></body></html>';

    $urls = (new LinkUrlParser)->extractUrls($html, 'https://example.com');

    expect($urls)->toBeEmpty();
});

it('does not take the text of cdata sections in xml for links', function () {
    $feed = '<feed><entry><title><![CDATA[<a href="https://attacker.example/">x</a>]]></title><link href="https://example.com/post"/></entry></feed>';

    $urls = (new LinkUrlParser)->withContentType('application/xml')->extractUrls($feed, 'https://example.com/');

    expect(array_map(fn ($extractedUrl) => $extractedUrl->url, $urls))->not->toContain('https://attacker.example/');
});

it('keeps parsing an xhtml page served as html as html', function () {
    $html = '<?xml version="1.0"?><html><head><script src="a.js"/></head><body><a href="/page">Page</a></body></html>';

    $urls = (new LinkUrlParser)->withContentType('text/html')->extractUrls($html, 'https://example.com/');

    expect(array_map(fn ($extractedUrl) => $extractedUrl->url, $urls))->toContain('https://example.com/page');
});
