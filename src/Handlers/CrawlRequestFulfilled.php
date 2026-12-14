<?php

namespace Spatie\Crawler\Handlers;

use Exception;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RedirectMiddleware;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\CrawlerRobots;
use Spatie\Crawler\CrawlResponse;
use Spatie\Crawler\CrawlUrl;
use Spatie\Crawler\Enums\ResourceType;
use Symfony\Component\Process\Exception\ProcessFailedException;

class CrawlRequestFulfilled
{
    public function __construct(protected Crawler $crawler) {}

    public function __invoke(ResponseInterface $response, mixed $index): void
    {
        try {
            $this->handle($response, $index);
        } finally {
            $response->getBody()->close();
            $this->crawler->applyDelay();
        }
    }

    protected function handle(ResponseInterface $response, mixed $index): void
    {
        $crawlUrl = $this->crawler->getCrawlQueue()->getUrlById($index);

        $body = $this->getBody($response);

        if ($body === '') {
            $crawlResponse = $this->createCrawlResponse($response, $crawlUrl, '');

            $this->crawler->recordCrawled();
            $this->crawler->getCrawlObservers()->crawled($crawlUrl, $crawlResponse, $this->crawler->getCrawlProgress());

            return;
        }

        $robots = new CrawlerRobots(
            $response->getHeaders(),
            $body,
            $this->crawler->mustRespectRobots()
        );

        $renderer = $this->crawler->getJavaScriptRenderer();

        if ($renderer !== null) {
            try {
                $body = $renderer->getRenderedHtml($crawlUrl->url);
            } catch (ProcessFailedException|JsonException $exception) {
                // ProcessFailedException comes from symfony/process, a transitive
                // dependency through spatie/browsershot. JsonException is thrown
                // by the CloudflareRenderer when the response can't be decoded.
                $request = new Request('GET', $crawlUrl->url);
                $exception = new RequestException($exception->getMessage(), $request);

                $this->crawler->recordFailed();
                $this->crawler->getCrawlObservers()->crawlFailed($crawlUrl, $exception, $this->crawler->getCrawlProgress());

                return;
            }

            $response = $response->withBody(Utils::streamFor($body));
        }

        $crawlResponse = $this->createCrawlResponse($response, $crawlUrl, $body);

        if ($robots->mayIndex()) {
            $this->crawler->recordCrawled();
            $this->crawler->getCrawlObservers()->crawled($crawlUrl, $crawlResponse, $this->crawler->getCrawlProgress());
        }

        if (! $robots->mayFollow()) {
            return;
        }

        $baseUrl = $this->getBaseUrl($response, $crawlUrl);

        $urlParser = $this->crawler->getUrlParser();
        $extractedUrls = $urlParser->extractUrls($body, $baseUrl);

        $maximumDepth = $this->crawler->getMaximumDepth();

        foreach ($extractedUrls as $extractedUrl) {
            if ($extractedUrl->isMalformed()) {
                $malformedCrawlUrl = new CrawlUrl(
                    url: $extractedUrl->url,
                    foundOnUrl: $baseUrl,
                    linkText: $extractedUrl->linkText,
                    depth: $crawlUrl->depth + 1,
                    resourceType: $extractedUrl->resourceType,
                );

                try {
                    $request = new Request('GET', $extractedUrl->url);
                } catch (Exception) {
                    $request = new Request('GET', $baseUrl);
                }

                $exception = new RequestException(
                    "Malformed URL `{$extractedUrl->url}`: {$extractedUrl->malformedReason}",
                    $request,
                );

                $this->crawler->recordFailed();
                $this->crawler->getCrawlObservers()->crawlFailed($malformedCrawlUrl, $exception, $this->crawler->getCrawlProgress());

                continue;
            }

            $newDepth = $crawlUrl->depth + 1;

            if ($maximumDepth !== null && $newDepth > $maximumDepth) {
                continue;
            }

            $this->crawler->addToCrawlQueue(new CrawlUrl(
                url: $this->removeForeignUserInfo($extractedUrl->url, $crawlUrl->url),
                foundOnUrl: $baseUrl,
                linkText: $extractedUrl->linkText,
                depth: $newDepth,
                resourceType: $extractedUrl->resourceType,
            ));
        }
    }

    protected function createCrawlResponse(ResponseInterface $response, CrawlUrl $crawlUrl, string $body): CrawlResponse
    {
        $crawlResponse = new CrawlResponse(
            $response,
            $crawlUrl->foundOnUrl,
            $crawlUrl->linkText,
            $crawlUrl->depth,
            $crawlUrl->resourceType ?? ResourceType::Link,
            $this->crawler->getTransferStats($crawlUrl->url),
        );
        $crawlResponse->setCachedBody($body);

        return $crawlResponse;
    }

    protected function getBaseUrl(ResponseInterface $response, CrawlUrl $crawlUrl): string
    {
        $redirectHistory = $response->getHeader(RedirectMiddleware::HISTORY_HEADER);

        if (empty($redirectHistory)) {
            return $crawlUrl->url;
        }

        return end($redirectHistory);
    }

    /**
     * Credentials in a link come from the page content, not from the caller. They
     * are only kept when the page itself was requested with the same credentials.
     */
    protected function removeForeignUserInfo(string $url, string $pageUrl): string
    {
        $userInfo = '#^https?://\K[^/?\#]*@#i';

        preg_match($userInfo, $url, $urlMatch);
        preg_match($userInfo, $pageUrl, $pageMatch);

        if ($urlMatch === $pageMatch) {
            return $url;
        }

        return preg_replace($userInfo, '', $url) ?? $url;
    }

    protected function getBody(ResponseInterface $response): string
    {
        $contentType = $response->getHeaderLine('Content-Type');

        if (! $this->isMimetypeAllowedToParse($contentType)) {
            return '';
        }

        return $this->convertBodyToString($response->getBody(), $this->crawler->getMaximumResponseSize());
    }

    protected function convertBodyToString(StreamInterface $bodyStream, int $readMaximumBytes = 1024 * 1024 * 2): string
    {
        if ($bodyStream->isSeekable()) {
            $bodyStream->rewind();
        }

        $body = '';
        $remaining = $readMaximumBytes;

        while ($remaining > 0) {
            try {
                $chunk = $bodyStream->read(min($remaining, 65536));
            } catch (Exception $exception) {
                break;
            }

            if ($chunk === '') {
                break;
            }

            $body .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $body;
    }

    protected function isMimetypeAllowedToParse(string $contentType): bool
    {
        if (empty($contentType)) {
            return true;
        }

        $allowedTypes = $this->crawler->getAllowedMimeTypes();

        if (! count($allowedTypes)) {
            return true;
        }

        foreach ($allowedTypes as $allowedType) {
            if (stristr($contentType, $allowedType) !== false) {
                return true;
            }
        }

        return false;
    }
}
