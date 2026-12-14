<?php

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Spatie\Crawler\LimitedCookieJar;

function extractCookies(CookieJar $cookieJar, string $url, array $setCookieHeaders): void
{
    $cookieJar->extractCookies(
        new Request('GET', $url),
        new Response(200, ['Set-Cookie' => $setCookieHeaders]),
    );
}

function setCookieHeaders(string $prefix, int $count): array
{
    return array_map(fn (int $number) => "{$prefix}{$number}=value", range(1, $count));
}

it('stores the cookies of a response', function () {
    $cookieJar = new LimitedCookieJar;

    extractCookies($cookieJar, 'https://example.com/', ['session=abc123; Path=/; Secure; HttpOnly; Max-Age=3600']);

    $cookie = $cookieJar->getCookieByName('session');

    expect($cookieJar)->toHaveCount(1);
    expect($cookie->getValue())->toBe('abc123');
    expect($cookie->getDomain())->toBe('example.com');
    expect($cookie->getSecure())->toBeTrue();
    expect($cookie->getHttpOnly())->toBeTrue();
    expect($cookie->getMaxAge())->toBe(3600);
});

it('behaves like the cookie jar of Guzzle when the limits are not reached', function () {
    $guzzleCookieJar = new CookieJar;
    $cookieJar = new LimitedCookieJar;

    foreach ([$guzzleCookieJar, $cookieJar] as $jar) {
        extractCookies($jar, 'https://example.com/shop/cart', [
            'host=1',
            'domain=2; Domain=example.com',
            'path=3; Path=/shop',
            'defaultPath=4; Path=relative',
            'secure=5; Secure; HttpOnly',
            'removed=6',
            'updated=7',
            'otherSite=8; Domain=another-site.com',
        ]);
        extractCookies($jar, 'https://example.com/', ['removed=; Max-Age=0', 'updated=9']);
    }

    expect($cookieJar->toArray())->toEqual($guzzleCookieJar->toArray());

    foreach (['https://example.com/', 'https://sub.example.com/shop/cart', 'http://example.com/shop'] as $url) {
        $cookieHeader = fn (CookieJar $jar) => $jar->withCookieHeader(new Request('GET', $url))->getHeaderLine('Cookie');

        expect($cookieHeader($cookieJar))->toBe($cookieHeader($guzzleCookieJar));
    }
});

it('does not store attributes a cookie jar does not use', function () {
    $cookieJar = new LimitedCookieJar;

    extractCookies($cookieJar, 'https://example.com/', ['session=abc123; Path=/; SameSite=Lax; aa; ab; ac=1']);

    expect($cookieJar->getCookieByName('session')->toArray())
        ->toHaveKey('Path', '/')
        ->not->toHaveKeys(['SameSite', 'aa', 'ab', 'ac']);
});

it('limits the number of cookies a response can set', function () {
    $cookieJar = new LimitedCookieJar;

    extractCookies($cookieJar, 'https://example.com/', [
        ...array_fill(0, 50, 'ignored=value; Domain=another-site.com'),
        'session=abc123',
    ]);

    expect($cookieJar)->toHaveCount(0);
});

it('limits the number of cookies per domain', function () {
    $cookieJar = new LimitedCookieJar;

    extractCookies($cookieJar, 'https://example.com/first', setCookieHeaders('first', 30));
    extractCookies($cookieJar, 'https://example.com/second', setCookieHeaders('second', 30));

    expect($cookieJar)->toHaveCount(50);
    expect($cookieJar->getCookieByName('second20'))->not->toBeNull();
    expect($cookieJar->getCookieByName('second21'))->toBeNull();

    extractCookies($cookieJar, 'https://other.example.com/', setCookieHeaders('other', 30));

    expect($cookieJar)->toHaveCount(80);
});

it('can update the cookies of a domain that reached the limit', function () {
    $cookieJar = new LimitedCookieJar;

    extractCookies($cookieJar, 'https://example.com/', setCookieHeaders('cookie', 50));
    extractCookies($cookieJar, 'https://example.com/', ['cookie1=updated', 'new=value']);

    expect($cookieJar)->toHaveCount(50);
    expect($cookieJar->getCookieByName('cookie1')->getValue())->toBe('updated');
    expect($cookieJar->getCookieByName('new'))->toBeNull();
});

it('limits the total number of cookies', function () {
    $cookieJar = new LimitedCookieJar;

    foreach (range(1, 70) as $host) {
        extractCookies($cookieJar, "https://host{$host}.example.com/", setCookieHeaders("host{$host}cookie", 50));
    }

    expect($cookieJar)->toHaveCount(3000);
    expect($cookieJar->getCookieByName('host60cookie50'))->not->toBeNull();
    expect($cookieJar->getCookieByName('host61cookie1'))->toBeNull();

    extractCookies($cookieJar, 'https://host1.example.com/', ['host1cookie1=updated']);

    expect($cookieJar)->toHaveCount(3000);
    expect($cookieJar->getCookieByName('host1cookie1')->getValue())->toBe('updated');
});

it('does not store cookies that are too large', function () {
    $cookieJar = new LimitedCookieJar;

    extractCookies($cookieJar, 'https://example.com/', [
        'large='.str_repeat('a', 4096),
        'path=value; Path=/'.str_repeat('a', 4096),
        'small='.str_repeat('a', 2048),
    ]);

    expect($cookieJar)->toHaveCount(1);
    expect($cookieJar->getCookieByName('small'))->not->toBeNull();
});

it('does not limit the cookies the application sets', function () {
    $cookies = array_map(fn (int $number) => new SetCookie([
        'Name' => "cookie{$number}",
        'Value' => str_repeat('a', 5000),
        'Domain' => 'example.com',
    ]), range(1, 60));

    $cookieJar = new LimitedCookieJar(cookieArray: $cookies);

    expect($cookieJar)->toHaveCount(60);

    $cookieJar->setCookie(new SetCookie(['Name' => 'another', 'Value' => 'value', 'Domain' => 'example.com']));

    expect($cookieJar)->toHaveCount(61);
});

it('does not store a cookie for a public suffix', function (string $url, string $domain) {
    $cookieJar = new LimitedCookieJar;

    extractCookies($cookieJar, $url, ["session=planted; Domain={$domain}; Path=/"]);

    expect($cookieJar)->toHaveCount(0);
})->with([
    'top-level domain' => ['https://attacker.com/', 'com'],
    'dotted top-level domain' => ['https://attacker.com/', '.com'],
    'second-level public suffix' => ['https://attacker.co.uk/', 'co.uk'],
]);

it('stores a cookie for a parent domain of the host or for a single-label host', function (string $url, string $domain) {
    $cookieJar = new LimitedCookieJar;

    extractCookies($cookieJar, $url, ["session=abc; Domain={$domain}; Path=/"]);

    expect($cookieJar)->toHaveCount(1);
})->with([
    'parent domain' => ['https://login.corp.test/', 'corp.test'],
    'parent under a public suffix' => ['https://login.example.co.uk/', 'example.co.uk'],
    'single-label host' => ['http://localhost/', 'localhost'],
]);
