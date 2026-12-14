<?php

use Spatie\Crawler\SafeDomCrawler;

it('does not parse xml that could have an internal dtd subset', function (string $xml) {
    $dom = new SafeDomCrawler;
    $dom->addXmlContent($xml);

    expect($dom)->toHaveCount(0);
})->with(function () {
    $xml = '<!DOCTYPE urlset [<!ENTITY host "example.com">]><urlset><url><loc>https://&host;/link1</loc></url></urlset>';

    return [
        'an internal subset' => ['<?xml version="1.0" encoding="UTF-8"?>'.$xml],
        'no xml declaration' => [$xml],
        'a default for a namespace declaration' => ['<?xml version="1.0"?><!DOCTYPE urlset [<!ATTLIST url xmlns:p CDATA "p">]><urlset><url/></urlset>'],
        'a comment that has a doctype' => ['<?xml version="1.0"?><!-- <!DOCTYPE urlset> -->'.$xml],
        'a system identifier with a bracket' => ['<?xml version="1.0"?>'.str_replace('urlset [', 'urlset SYSTEM "a>b" [', $xml)],
        'utf-7' => ['<?xml version="1.0" encoding="UTF-7"?>'.str_replace('<!', '+ADw-!', $xml)],
        'utf-7 after a byte order mark' => ["\xEF\xBB\xBF".'<?xml version="1.0" encoding="UTF-7"?>'.str_replace('<!', '+ADw-!', $xml)],
        'utf-16 with a byte order mark' => ["\xFF\xFE".mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8')],
        'utf-16 without a byte order mark' => [mb_convert_encoding('<?xml version="1.0"?>'.$xml, 'UTF-16LE', 'UTF-8')],
        'utf-16 after the xml declaration' => ['<?xml version="1.0" encoding="UTF-16LE"'.mb_convert_encoding('?>'.$xml, 'UTF-16LE', 'UTF-8')],
    ];
});

it('parses xml with a doctype that has no internal subset', function (string $prolog) {
    $dom = new SafeDomCrawler;
    $dom->addXmlContent($prolog.'<urlset><url><loc>https://example.com/link1</loc></url></urlset>');

    expect($dom->filterXPath('//loc')->text())->toBe('https://example.com/link1');
})->with([
    'no doctype' => ['<?xml version="1.0" encoding="UTF-8"?>'],
    'no xml declaration' => ['<!DOCTYPE urlset>'],
    'a name' => ['<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE urlset>'],
    'a system identifier' => ['<?xml version="1.0"?><!DOCTYPE urlset SYSTEM "https://example.com/sitemap.dtd">'],
    'a public identifier' => ["<?xml version='1.0' encoding='iso-8859-1' standalone='yes'?>\n<!DOCTYPE urlset PUBLIC '-//Example//DTD Sitemap//EN' 'https://example.com/sitemap.dtd' >"],
    'a byte order mark' => ["\xEF\xBB\xBF".'<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE urlset>'],
    'a doctype in a comment' => ['<?xml version="1.0"?><!-- <!DOCTYPE html> -->'],
]);
