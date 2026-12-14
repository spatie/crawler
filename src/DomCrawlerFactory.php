<?php

namespace Spatie\Crawler;

use Dom\HTMLDocument;
use DOMElement;
use Symfony\Component\DomCrawler\Crawler as DomCrawler;
use ValueError;

class DomCrawlerFactory
{
    /**
     * Left to detect the charset itself, DomCrawler takes the first `charset=`
     * it sees anywhere inside a `<meta` tag, also inside the text of a
     * description or an `og:title`. A visitor who wrote that text would choose
     * how the page is decoded, and in an encoding like ISO-2022-JP other
     * escaped text on the page can swallow quotes and become markup.
     *
     * So we decide the charset here, like a browser does: the given charset
     * (the one of the `Content-Type` header) comes first, then the charset that
     * a real `<meta>` element declares, then UTF-8 or ISO-8859-1 (which HTML
     * reads as windows-1252), as DomCrawler would have picked.
     */
    public static function create(string $html, ?string $baseUrl = null, ?string $charset = null, bool $isXml = false): DomCrawler
    {
        // HTML has no CDATA sections, so XML that is parsed as HTML would turn the
        // escaped text inside them into elements. XML is recognised by its media
        // type or by its declaration, also after a byte order mark or whitespace.
        $xml = ltrim($html, "\xEF\xBB\xBF \t\r\n");

        if ($isXml || str_starts_with($xml, '<?xml')) {
            // XML declares its own encoding
            $domCrawler = new SafeDomCrawler(null, $baseUrl);
            $domCrawler->addXmlContent($xml);

            // Broken XML yields no document; the HTML parser below recovers what it
            // can. XML with correctly escaped CDATA never ends up there.
            if ($domCrawler->count() > 0 || $domCrawler->refusedXml) {
                return $domCrawler;
            }
        }

        if (str_starts_with($html, "\xEF\xBB\xBF")) {
            // A byte order mark outranks every declared charset
            $charset = 'UTF-8';
        }

        $encoding = self::encoding($charset);

        if ($encoding !== null) {
            return self::parseHtml($html, $baseUrl, $encoding);
        }

        $encoding = preg_match('//u', $html) ? 'UTF-8' : 'windows-1252';

        $domCrawler = self::parseHtml($html, $baseUrl, $encoding);

        $declaredEncoding = self::declaredEncoding($domCrawler);

        if ($declaredEncoding === null || $declaredEncoding === $encoding) {
            return $domCrawler;
        }

        return self::parseHtml($html, $baseUrl, $declaredEncoding);
    }

    /** Whether a `Content-Type` is XML, apart from XHTML, which is often served for HTML parsers too */
    public static function isXmlContentType(string $contentType): bool
    {
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        return in_array($mediaType, ['application/xml', 'text/xml'], true)
            || (str_ends_with($mediaType, '+xml') && $mediaType !== 'application/xhtml+xml');
    }

    public static function charsetFromContentType(string $contentType): ?string
    {
        if (! preg_match('/charset\s*=\s*["\']?([a-zA-Z0-9_:.\-]+)/i', $contentType, $matches)) {
            return null;
        }

        return $matches[1];
    }

    protected static function parseHtml(string $html, ?string $baseUrl, string $encoding): DomCrawler
    {
        $domCrawler = new SafeDomCrawler(null, $baseUrl);
        $domCrawler->addHtmlContent($html, $encoding);

        return $domCrawler;
    }

    /**
     * The encoding of the first `<meta charset>` or `<meta http-equiv="Content-Type">`
     * element of a document that was parsed with an ASCII compatible encoding.
     */
    protected static function declaredEncoding(DomCrawler $domCrawler): ?string
    {
        foreach ($domCrawler->filterXPath('//meta[@charset or @http-equiv]') as $meta) {
            if (! $meta instanceof DOMElement) {
                continue;
            }

            if ($meta->hasAttribute('charset')) {
                $charset = $meta->getAttribute('charset');
            } elseif (strcasecmp(trim($meta->getAttribute('http-equiv')), 'content-type') === 0) {
                $charset = self::charsetFromContentType($meta->getAttribute('content'));
            } else {
                continue;
            }

            $encoding = self::encoding($charset);

            if ($encoding === null) {
                continue;
            }

            // The element could not have been found in a UTF-16 document,
            // so browsers read such a declaration as UTF-8 too.
            return str_starts_with($encoding, 'UTF-16') ? 'UTF-8' : $encoding;
        }

        return null;
    }

    /** The name of the encoding the HTML parser uses for a charset, null when it does not know the charset. */
    protected static function encoding(?string $charset): ?string
    {
        if ($charset === null) {
            return null;
        }

        try {
            return HTMLDocument::createFromString('', LIBXML_NOERROR, trim($charset))->inputEncoding;
        } catch (ValueError) {
            return null;
        }
    }
}
