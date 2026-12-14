<?php

namespace Spatie\Crawler\JavaScriptRenderers;

use Spatie\Browsershot\Browsershot;

class BrowsershotRenderer implements ReportsFinalUrl
{
    public function __construct(
        protected Browsershot $browsershot = new Browsershot,
    ) {}

    public function getRenderedHtml(string $url): string
    {
        return $this->browsershot->setUrl($url)->bodyHtml();
    }

    public function getFinalUrl(): ?string
    {
        // Browsershot records every navigation of the page during the same
        // browser run, the last one is the document the HTML was taken from.
        if (! method_exists($this->browsershot, 'getOutput')) {
            return null;
        }

        $navigations = $this->browsershot->getOutput()?->getRedirectHistory() ?? [];

        return end($navigations)['url'] ?? null;
    }
}
