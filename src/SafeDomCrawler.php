<?php

namespace Spatie\Crawler;

use Symfony\Component\DomCrawler\Crawler;

/**
 * XML lets a document declare entities and default attributes in the internal
 * subset of its document type declaration, `<!DOCTYPE name [...]>`, which the
 * parser then applies to the rest of the document. With those, a small response
 * can take many times its size in memory that `memory_limit` does not see, or
 * keep the parser busy for a very long time. Neither a page nor a sitemap needs
 * them, so a document that could have such a subset is not parsed. A doctype
 * that only names a DTD, like the one of an XHTML page, is harmless: the DTD is
 * never loaded.
 */
class SafeDomCrawler extends Crawler
{
    protected const XML_DECLARATION = '/^<\?xml\s+version\s*=\s*(["\'])[^"\']*\1(?:\s+encoding\s*=\s*(["\'])(?<encoding>[^"\']*)\2)?(?:\s+standalone\s*=\s*(["\'])[^"\']*\4)?\s*\?>/';

    /**
     * The ASCII-compatible encodings of the WHATWG Encoding Standard. In these,
     * the bytes of `<!DOCTYPE` and of the characters that delimit the
     * declaration cannot mean anything else. In other encodings, like UTF-7 or
     * UTF-16, a declaration can be written so that looking for it finds nothing.
     */
    protected const ASCII_COMPATIBLE_ENCODINGS = '/^(?:utf-?8|(?:us-)?ascii|ibm866|iso-8859-\d{1,2}|koi8-[ru]|macintosh|windows-(?:874|125\d)|x-mac-cyrillic|gbk|gb2312|gb18030|big5|euc-jp|shift_jis|euc-kr)$/i';

    protected const DOCTYPE_WITHOUT_INTERNAL_SUBSET = '/<!DOCTYPE\s+[^\s\[<>"\']+(?:\s+(?:SYSTEM|PUBLIC\s+(?:"[^"\[<>]*"|\'[^\'\[<>]*\'))\s+(?:"[^"\[<>]*"|\'[^\'\[<>]*\'))?\s*>/';

    public bool $refusedXml = false;

    public function addXmlContent(string $content, string $charset = 'UTF-8', int $options = LIBXML_NONET): void
    {
        if ($this->mayHaveInternalSubset($content)) {
            $this->refusedXml = true;
            $content = '';
        }

        parent::addXmlContent($content, $charset, $options);
    }

    protected function mayHaveInternalSubset(string $xml): bool
    {
        // The parent removes a default namespace like this before it parses the
        // content. The bytes that are checked must be the bytes that are parsed.
        if (! str_contains($xml, 'xmlns:')) {
            $xml = str_replace('xmlns', 'ns', $xml);
        }

        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }

        // Without an encoding declaration, the parser takes anything but this
        // for UTF-16, UTF-32 or EBCDIC, or does not parse it at all.
        if (str_contains($xml, "\0") || ! str_starts_with(ltrim($xml), '<')) {
            return true;
        }

        if (preg_match('/^<\?xml\s/', $xml)) {
            if (! preg_match(self::XML_DECLARATION, $xml, $declaration)) {
                return true;
            }

            $encoding = $declaration['encoding'] ?? '';

            if ($encoding !== '' && ! preg_match(self::ASCII_COMPATIBLE_ENCODINGS, $encoding)) {
                return true;
            }
        }

        // Every document type declaration has to be one without an internal subset
        return substr_count($xml, '<!DOCTYPE') !== preg_match_all(self::DOCTYPE_WITHOUT_INTERNAL_SUBSET, $xml);
    }
}
