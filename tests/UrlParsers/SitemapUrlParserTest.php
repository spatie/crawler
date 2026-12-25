<?php

use Spatie\Crawler\Test\TestClasses\Log;
use Spatie\Crawler\UrlParsers\SitemapUrlParser;

beforeEach(function () {
    Log::reset();
});

it('should extract child sitemaps from sitemap index', function () {
    createCrawler('https://example.com/sitemap_index.xml')
        ->fake(sitemapFakes())
        ->parseSitemaps()
        ->start();

    expect([
        ['url' => 'https://example.com/sitemap1.xml', 'foundOn' => 'https://example.com/sitemap_index.xml'],
        ['url' => 'https://example.com/sitemap2.xml', 'foundOn' => 'https://example.com/sitemap_index.xml'],
    ])->each->toBeCrawledOnce();
});

it('should extract urls from a sitemap that declares additional namespaces', function () {
    createCrawler('https://example.com/sitemap_namespaced.xml')
        ->fake(sitemapFakes())
        ->parseSitemaps()
        ->start();

    expect([
        ['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/sitemap_namespaced.xml'],
        ['url' => 'https://example.com/link2', 'foundOn' => 'https://example.com/sitemap_namespaced.xml'],
    ])->each->toBeCrawledOnce();
});

it('should not extract image urls from a sitemap using the image extension', function () {
    createCrawler('https://example.com/sitemap_namespaced.xml')
        ->fake(sitemapFakes())
        ->parseSitemaps()
        ->start();

    expect([
        'url' => 'https://example.com/image1.jpg',
        'foundOn' => 'https://example.com/sitemap_namespaced.xml',
    ])->notToBeCrawled();
});

it('should extract urls from sitemaps through sitemap index', function () {
    createCrawler('https://example.com/sitemap_index.xml')
        ->fake(sitemapFakes())
        ->parseSitemaps()
        ->start();

    expect([
        ['url' => 'https://example.com/', 'foundOn' => 'https://example.com/sitemap1.xml'],
        ['url' => 'https://example.com/link1', 'foundOn' => 'https://example.com/sitemap1.xml'],
        ['url' => 'https://example.com/link1-next', 'foundOn' => 'https://example.com/sitemap2.xml'],
        ['url' => 'https://example.com/link1-prev', 'foundOn' => 'https://example.com/sitemap2.xml'],
        ['url' => 'https://example.com/link2', 'foundOn' => 'https://example.com/sitemap2.xml'],
        ['url' => 'https://example.com/link3', 'foundOn' => 'https://example.com/sitemap2.xml'],
    ])->each->toBeCrawledOnce();
});

it('should mark urls that cannot be turned into a request as malformed', function () {
    $sitemap = '<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
   <url>
       <loc>https://example.com:+443/link1</loc>
   </url>
   <url>
       <loc>https://example.com/link1</loc>
   </url>
</urlset>';

    $urls = (new SitemapUrlParser)->extractUrls($sitemap, 'https://example.com/sitemap.xml');

    expect($urls)->toHaveCount(2);
    expect($urls[0]->url)->toBe('https://example.com:+443/link1');
    expect($urls[0]->malformedReason)->toBe('Unable to parse URI: https://example.com:+443/link1');
    expect($urls[1]->url)->toBe('https://example.com/link1');
    expect($urls[1]->isMalformed())->toBeFalse();
});

it('should extract urls from nested url elements in document order', function () {
    $sitemap = '<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
   <url>
       <loc>https://example.com/link1</loc>
       <url><loc>https://example.com/link2</loc></url>
       <loc>https://example.com/link3</loc>
       <sitemap><loc>https://example.com/link4</loc></sitemap>
   </url>
   <loc>https://example.com/not-in-a-url</loc>
</urlset>';

    $urls = (new SitemapUrlParser)->extractUrls($sitemap, 'https://example.com/sitemap.xml');

    expect(array_map(fn ($url) => $url->url, $urls))->toBe([
        'https://example.com/link1',
        'https://example.com/link2',
        'https://example.com/link3',
        'https://example.com/link4',
    ]);
});

it('extracts urls with colliding array key hashes as fast as other urls', function () {
    $extractUrls = function (array $urls) {
        $entries = implode('', array_map(fn (string $url) => "<url><loc>{$url}</loc></url>", $urls));
        $startedAt = microtime(true);

        $extractedUrls = (new SitemapUrlParser)->extractUrls("<urlset>{$entries}</urlset>", 'https://example.com/sitemap.xml');

        return [count($extractedUrls), microtime(true) - $startedAt];
    };

    [$count, $seconds] = $extractUrls(urlsWithArrayKeyHashes(30_000, colliding: false));
    [$collidingCount, $collidingSeconds] = $extractUrls(urlsWithArrayKeyHashes(30_000, colliding: true));

    expect($count)->toBe(30_000);
    expect($collidingCount)->toBe(30_000);
    expect($collidingSeconds)->toBeLessThan($seconds * 5);
});

it('should not parse a sitemap that has an internal dtd subset', function () {
    $sitemap = '<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE urlset [<!ENTITY host "example.com">]>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
   <url><loc>https://&host;/link1</loc></url>
</urlset>';

    $urls = (new SitemapUrlParser)->extractUrls($sitemap, 'https://example.com/sitemap.xml');

    expect($urls)->toBeEmpty();
});

it('should parse a sitemap with a doctype that has no internal subset', function () {
    $sitemap = '<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE urlset SYSTEM "https://example.com/sitemap.dtd">
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
   <url><loc>https://example.com/link1</loc></url>
</urlset>';

    $urls = (new SitemapUrlParser)->extractUrls($sitemap, 'https://example.com/sitemap.xml');

    expect($urls)->toHaveCount(1);
    expect($urls[0]->url)->toBe('https://example.com/link1');
});

it('should not extract a loc that contains other elements', function (string $sitemap) {
    $urls = (new SitemapUrlParser)->extractUrls($sitemap, 'https://example.com/sitemap.xml');

    expect(array_map(fn ($extractedUrl) => $extractedUrl->url, $urls))->toBe([
        'https://example.com/link1',
        'https://example.com/link4?text',
    ]);
})->with([
    'unclosed loc elements' => [
        '<urlset>'
        .'<url><loc>https://example.com/link1</loc></url>'
        .'<url><loc>https://example.com/link2?<url><loc>https://example.com/link3?<url><loc>https://example.com/link4?text',
    ],
    'nested loc elements in xml' => [
        '<?xml version="1.0" encoding="UTF-8"?>'
        .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
        .'<url><loc>https://example.com/link1</loc></url>'
        .'<url><loc>https://example.com/link2?<url><loc>https://example.com/link3?<url><loc>https://example.com/link4?text</loc></url></loc></url></loc></url>'
        .'</urlset>',
    ],
]);

it('does not take the text of cdata sections for elements', function (string $prefix) {
    $sitemap = $prefix.'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
        .'<url><loc>https://example.com/page</loc><title><![CDATA[</title><url><loc>https://attacker.example/</loc></url>]]></title></url>'
        .'</urlset>';

    $urls = (new SitemapUrlParser)->extractUrls($sitemap, 'https://example.com/sitemap.xml');

    expect(array_map(fn ($extractedUrl) => $extractedUrl->url, $urls))->toBe(['https://example.com/page']);
})->with([
    'no declaration' => [''],
    'byte order mark before the declaration' => ["\xEF\xBB\xBF<?xml version=\"1.0\"?>"],
    'blank line before the declaration' => ["\n<?xml version=\"1.0\"?>"],
]);

it('extracts sitemap urls with an uppercase scheme', function () {
    $urls = (new SitemapUrlParser)->extractUrls('<urlset><url><loc>HTTPS://example.com/page</loc></url></urlset>', 'https://example.com/sitemap.xml');

    expect(array_column($urls, 'url'))->toBe(['HTTPS://example.com/page']);
});
