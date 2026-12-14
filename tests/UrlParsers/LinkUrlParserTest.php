<?php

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
