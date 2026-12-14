<?php

namespace Spatie\Crawler\JavaScriptRenderers;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;

class CloudflareRenderer implements JavaScriptRenderer
{
    public function __construct(
        protected string $endpoint,
        protected Client $client = new Client([
            RequestOptions::CONNECT_TIMEOUT => 10,
            RequestOptions::TIMEOUT => 30,
        ]),
    ) {}

    public function getRenderedHtml(string $url): string
    {
        $response = $this->client->post($this->endpoint, [
            'json' => ['url' => $url],
        ]);

        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        return $data['content'] ?? '';
    }
}
