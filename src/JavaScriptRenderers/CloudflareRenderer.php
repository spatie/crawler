<?php

namespace Spatie\Crawler\JavaScriptRenderers;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use RuntimeException;

class CloudflareRenderer implements ReportsFinalUrl
{
    protected ?string $finalUrl = null;

    public function __construct(
        protected string $endpoint,
        protected Client $client = new Client([
            RequestOptions::CONNECT_TIMEOUT => 10,
            RequestOptions::TIMEOUT => 30,
        ]),
        protected int $maximumResponseSize = 1024 * 1024 * 12,
    ) {}

    public function getRenderedHtml(string $url): string
    {
        $this->finalUrl = null;

        $response = $this->client->post($this->endpoint, [
            'json' => ['url' => $url],
        ]);

        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $json = '';

        while (! $body->eof()) {
            $chunk = $body->read(65536);

            if ($chunk === '') {
                break;
            }

            $json .= $chunk;

            if (strlen($json) > $this->maximumResponseSize) {
                throw new RuntimeException("The rendering response for `{$url}` exceeds {$this->maximumResponseSize} bytes");
            }
        }

        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        $this->finalUrl = is_string($data['url'] ?? null) ? $data['url'] : null;

        return $data['content'] ?? '';
    }

    public function getFinalUrl(): ?string
    {
        return $this->finalUrl;
    }
}
