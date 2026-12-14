<?php

namespace Spatie\Crawler\CrawlQueues;

interface TracksExecutionTime
{
    public function getExecutionTime(): int;

    public function addExecutionTime(int $seconds): void;
}
