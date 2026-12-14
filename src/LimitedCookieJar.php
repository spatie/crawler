<?php

namespace Spatie\Crawler;

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * All hosts that are visited during a crawl share one cookie jar, which is
 * kept until the crawl ends. To keep a crawled site from filling it up, this
 * jar limits what responses can store in it. The limits per cookie, per
 * domain and in total are the ones of RFC 6265 section 6.1. Attributes that
 * a cookie jar does not use are not stored.
 */
class LimitedCookieJar extends CookieJar
{
    protected const MAX_COOKIES = 3000;

    protected const MAX_COOKIES_PER_DOMAIN = 50;

    protected const MAX_COOKIES_PER_RESPONSE = 50;

    protected const MAX_COOKIE_LENGTH = 4096;

    protected const ATTRIBUTES = [
        'Name', 'Value', 'Domain', 'Path', 'Max-Age', 'Expires', 'Secure', 'Discard', 'HttpOnly', 'HostOnly',
    ];

    protected bool $extractingCookies = false;

    public function extractCookies(RequestInterface $request, ResponseInterface $response): void
    {
        $setCookieHeaders = $response->getHeader('Set-Cookie');

        if (count($setCookieHeaders) > static::MAX_COOKIES_PER_RESPONSE) {
            $response = $response->withHeader(
                'Set-Cookie',
                array_slice($setCookieHeaders, 0, static::MAX_COOKIES_PER_RESPONSE),
            );
        }

        $this->extractingCookies = true;

        try {
            parent::extractCookies($request, $response);
        } finally {
            $this->extractingCookies = false;
        }
    }

    public function setCookie(SetCookie $cookie): bool
    {
        // Cookies the application puts in the jar itself are not limited
        if (! $this->extractingCookies) {
            return parent::setCookie($cookie);
        }

        $cookie = new SetCookie(array_intersect_key($cookie->toArray(), array_flip(static::ATTRIBUTES)));

        if (strlen((string) $cookie) > static::MAX_COOKIE_LENGTH) {
            return false;
        }

        if (! $this->hasRoomFor($cookie)) {
            return false;
        }

        return parent::setCookie($cookie);
    }

    protected function hasRoomFor(SetCookie $cookie): bool
    {
        $cookiesOfDomain = 0;

        foreach ($this as $storedCookie) {
            if ($storedCookie->getDomain() !== $cookie->getDomain()) {
                continue;
            }

            // A cookie that is already in the jar is updated or removed, which takes no room
            if ($storedCookie->getName() === $cookie->getName()
                && $storedCookie->getPath() === $cookie->getPath()
                && $this->isHostOnly($storedCookie) === $this->isHostOnly($cookie)
            ) {
                return true;
            }

            $cookiesOfDomain++;
        }

        return $cookiesOfDomain < static::MAX_COOKIES_PER_DOMAIN
            && $this->count() < static::MAX_COOKIES;
    }

    protected function isHostOnly(SetCookie $cookie): bool
    {
        // Guzzle 7 does not have host-only cookies
        return $cookie->toArray()['HostOnly'] ?? false;
    }
}
