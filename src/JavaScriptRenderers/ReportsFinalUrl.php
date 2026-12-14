<?php

namespace Spatie\Crawler\JavaScriptRenderers;

interface ReportsFinalUrl extends JavaScriptRenderer
{
    /**
     * The URL of the document that the last call to getRenderedHtml() took its
     * HTML from. It differs from the URL that was passed to that call when the
     * page navigated away while rendering.
     */
    public function getFinalUrl(): ?string;
}
