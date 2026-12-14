<?php

namespace Spatie\Crawler\JavaScriptRenderers;

use Spatie\Browsershot\Browsershot;

class BrowsershotRenderer implements JavaScriptRenderer
{
    public function __construct(
        protected Browsershot $browsershot = new Browsershot,
    ) {}

    public function getRenderedHtml(string $url): string
    {
        return $this->browsershot->setUrl($url)->bodyHtml();
    }
}
