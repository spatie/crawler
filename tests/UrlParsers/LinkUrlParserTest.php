<?php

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

it('marks urls that cannot be turned into a request as malformed', function (string $href, string $reason) {
    $parser = new LinkUrlParser;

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
    'port with a sign' => ['https://example.com:+443/path', 'Unable to parse URI: https://example.com:+443/path'],
    'space in the host' => ['https://exa mple.com/path', 'Invalid host: exa mple.com'],
]);

it('does not mark links with other schemes as malformed', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="mailto:in fo@exa mple.com">mail</a><a href="ftp://exa mple.com/">ftp</a></body></html>';

    expect($parser->extractUrls($html, 'https://example.com'))->toBeEmpty();
});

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

it('preserves userinfo when normalizing dot segments', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="https://user:pass@example.com/a/b/../c">link</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls)->not->toBeEmpty();
    expect($urls[0]->url)->toBe('https://user:pass@example.com/a/c');
});

it('leaves urls without dot segments unchanged', function () {
    $parser = new LinkUrlParser;

    $html = '<html><body><a href="https://example.com/a/b/c">link</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls)->not->toBeEmpty();
    expect($urls[0]->url)->toBe('https://example.com/a/b/c');
});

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

it('keeps the text of xml entities in link text', function () {
    $parser = new LinkUrlParser;

    $xml = '<?xml version="1.0"?><!DOCTYPE root [<!ENTITY first "one <b>two</b>"><!ENTITY second "three">]><root><a href="https://example.com/page">&first; <![CDATA[<cdata>]]></a></root>';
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

    $html = '<html><body><a href="https://example.com/&#1;">'.str_repeat('lorem ', 700).'</a></body></html>';
    $urls = $parser->extractUrls($html, 'https://example.com');

    expect($urls[0]->isMalformed())->toBeTrue();
    expect(strlen($urls[0]->linkText))->toBe(4000);
});
