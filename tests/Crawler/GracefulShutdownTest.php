<?php

use Spatie\Crawler\Crawler;
use Spatie\Crawler\Enums\FinishReason;
use Spatie\Crawler\Test\TestClasses\Log;

beforeEach(function () {
    Log::reset();

    if (extension_loaded('pcntl')) {
        $this->signalHandlers = [
            SIGINT => pcntl_signal_get_handler(SIGINT),
            SIGTERM => pcntl_signal_get_handler(SIGTERM),
        ];
        $this->asyncSignals = pcntl_async_signals();
    }
});

afterEach(function () {
    if (extension_loaded('pcntl')) {
        foreach ($this->signalHandlers as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }

        pcntl_async_signals($this->asyncSignals);
    }
});

it('stops crawling when shouldStop is set', function () {
    $crawled = [];

    $crawler = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->depth(3)
        ->concurrency(1)
        ->onCrawled(function (string $url) use (&$crawled, &$crawler) {
            $crawled[] = $url;

            // Simulate a graceful stop after the first page
            if (count($crawled) === 1) {
                invade($crawler)->shouldStop = true;
            }
        });

    $reason = $crawler->start();

    // Should have crawled fewer URLs than a full crawl
    expect(count($crawled))->toBeLessThan(10);
    expect(count($crawled))->toBeGreaterThanOrEqual(1);
    expect($reason)->toBe(FinishReason::Interrupted);
});

it('stops crawling when shouldStopCallback returns true immediately', function () {
    $crawled = [];

    $reason = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->depth(3)
        ->concurrency(1)
        ->shouldStopCallback(fn (Crawler $crawler) => true)
        ->onCrawled(function (string $url) use (&$crawled) {
            $crawled[] = $url;
        })
        ->start();

    expect($crawled)->toBeEmpty();
    expect($reason)->toBe(FinishReason::Interrupted);
});

it('stops crawling when shouldStopCallback becomes true between requests', function () {
    $crawled = [];
    $shouldStop = false;

    $reason = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->depth(3)
        ->concurrency(1)
        ->shouldStopCallback(function (Crawler $crawler) use (&$shouldStop) {
            return $shouldStop;
        })
        ->onCrawled(function (string $url) use (&$crawled, &$shouldStop) {
            $crawled[] = $url;

            if (count($crawled) === 1) {
                $shouldStop = true;
            }
        })
        ->start();

    expect(count($crawled))->toBe(1);
    expect($reason)->toBe(FinishReason::Interrupted);
});

it('calls finishedCrawling after graceful shutdown', function () {
    $finishedCalled = false;

    $crawler = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->concurrency(1)
        ->onFinished(function (FinishReason $reason) use (&$finishedCalled) {
            $finishedCalled = true;
        })
        ->onCrawled(function (string $url) use (&$crawler) {
            $reflection = new ReflectionProperty($crawler, 'shouldStop');
            $reflection->setValue($crawler, true);
        });

    $crawler->start();

    expect($finishedCalled)->toBeTrue();
});

it('resets shouldStop between crawls', function () {
    $crawler = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->depth(0)
        ->concurrency(1);

    // First crawl: set shouldStop before starting
    invade($crawler)->shouldStop = true;

    $firstCrawled = [];
    $crawler->onCrawled(function (string $url) use (&$firstCrawled) {
        $firstCrawled[] = $url;
    });

    // start() should reset shouldStop, so the crawl runs normally
    $crawler->start();

    expect(count($firstCrawled))->toBeGreaterThanOrEqual(1);
});

it('restores the signal handler that was installed before the crawl', function () {
    if (! extension_loaded('pcntl')) {
        $this->markTestSkipped('pcntl extension is not loaded');
    }

    $handler = function () {};
    pcntl_signal(SIGTERM, $handler);

    try {
        Crawler::create('https://example.com')
            ->fake(fullSiteFakes())
            ->depth(0)
            ->start();

        expect(pcntl_signal_get_handler(SIGTERM))->toBe($handler);
    } finally {
        pcntl_signal(SIGTERM, SIG_DFL);
    }
});

it('passes a signal on to the handler that was installed before, once the crawl has stopped', function () {
    if (! extension_loaded('pcntl') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl and posix extensions are required');
    }

    $receivedSignal = null;
    $receivedSignalDuringCrawl = null;

    pcntl_signal(SIGTERM, function (int $signal) use (&$receivedSignal) {
        $receivedSignal = $signal;
    });

    try {
        $reason = Crawler::create('https://example.com')
            ->fake(fullSiteFakes())
            ->depth(0)
            ->onCrawled(function () use (&$receivedSignal, &$receivedSignalDuringCrawl) {
                posix_kill(getmypid(), SIGTERM);

                $receivedSignalDuringCrawl = $receivedSignal;
            })
            ->start();

        expect($reason)->toBe(FinishReason::Interrupted);
        expect($receivedSignalDuringCrawl)->toBeNull();
        expect($receivedSignal)->toBe(SIGTERM);
    } finally {
        pcntl_signal(SIGTERM, SIG_DFL);
    }
});

it('still stops on a signal when the previous handler was default or ignored', function (string $handlerName) {
    if (! extension_loaded('pcntl') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl and posix extensions are required');
    }

    $handler = constant($handlerName);
    pcntl_signal(SIGTERM, $handler);

    $reason = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->concurrency(1)
        ->onCrawled(fn () => posix_kill(getmypid(), SIGTERM))
        ->start();

    expect($reason)->toBe(FinishReason::Interrupted);
    expect(pcntl_signal_get_handler(SIGTERM))->toBe($handler);
})->with(['SIG_DFL', 'SIG_IGN']);

it('leaves a signal handler alone when the crawler cannot put it back', function () {
    if (! extension_loaded('pcntl')) {
        $this->markTestSkipped('pcntl extension is not loaded');
    }

    $host = new class
    {
        public function listen(): void
        {
            pcntl_signal(SIGTERM, [$this, 'stop']);
        }

        private function stop(): void {}
    };

    $host->listen();

    try {
        $reason = Crawler::create('https://example.com')
            ->fake(fullSiteFakes())
            ->depth(0)
            ->start();

        expect($reason)->toBe(FinishReason::Completed);
        expect(pcntl_signal_get_handler(SIGTERM))->toBe([$host, 'stop']);
    } finally {
        pcntl_signal(SIGTERM, SIG_DFL);
    }
});

it('restores both handlers after an early stop or exception', function (bool $throws) {
    if (! extension_loaded('pcntl')) {
        $this->markTestSkipped('pcntl extension is not loaded');
    }

    $handler = function () {};
    pcntl_signal(SIGINT, $handler);
    pcntl_signal(SIGTERM, SIG_IGN);

    $exception = new RuntimeException('Crawl stopped');
    $crawler = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->shouldStopCallback(function () use ($throws, $exception) {
            if ($throws) {
                throw $exception;
            }

            return true;
        });

    if ($throws) {
        expect(fn () => $crawler->start())->toThrow($exception);
    } else {
        expect($crawler->start())->toBe(FinishReason::Interrupted);
    }

    expect(pcntl_signal_get_handler(SIGINT))->toBe($handler);
    expect(pcntl_signal_get_handler(SIGTERM))->toBe(SIG_IGN);
})->with([false, true]);

it('stops on either signal and restores the handlers even when the crawl throws', function (string $signalName, bool $throws) {
    if (! extension_loaded('pcntl') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl and posix extensions are required');
    }

    $signal = constant($signalName);
    $receivedSignals = [];
    $handler = function (int $signal, ?array $signalInfo) use (&$receivedSignals) {
        $receivedSignals[] = [$signal, $signalInfo['signo']];
    };
    pcntl_signal($signal, $handler);

    $exception = new RuntimeException('Crawl failed after signal');
    $crawler = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->concurrency(1)
        ->onCrawled(function () use ($signal, $throws, $exception, &$receivedSignals) {
            posix_kill(getmypid(), $signal);

            expect($receivedSignals)->toBeEmpty();

            if ($throws) {
                throw $exception;
            }
        });

    if ($throws) {
        expect(fn () => $crawler->start())->toThrow($exception);
    } else {
        expect($crawler->start())->toBe(FinishReason::Interrupted);
    }

    expect($crawler->getCrawlProgress()->urlsCrawled)->toBe(1);
    expect($receivedSignals)->toBe([[$signal, $signal]]);
    expect(pcntl_signal_get_handler($signal))->toBe($handler);
})->with(['SIGINT', 'SIGTERM'])->with([false, true]);

it('passes a nested crawl signal through the outer crawl before notifying the application', function () {
    if (! extension_loaded('pcntl') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl and posix extensions are required');
    }

    $receivedSignals = [];
    $handler = function (int $signal) use (&$receivedSignals) {
        $receivedSignals[] = $signal;
    };
    pcntl_signal(SIGTERM, $handler);

    $reason = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->concurrency(1)
        ->onCrawled(function () use (&$receivedSignals) {
            $innerReason = Crawler::create('https://example.com')
                ->fake(fullSiteFakes())
                ->concurrency(1)
                ->onCrawled(fn () => posix_kill(getmypid(), SIGTERM))
                ->start();

            expect($innerReason)->toBe(FinishReason::Interrupted);
            expect($receivedSignals)->toBeEmpty();
        })
        ->start();

    expect($reason)->toBe(FinishReason::Interrupted);
    expect($receivedSignals)->toBe([SIGTERM]);
    expect(pcntl_signal_get_handler(SIGTERM))->toBe($handler);
});

it('keeps pending signals when a restored handler starts another crawl on the same instance', function () {
    if (! extension_loaded('pcntl') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl and posix extensions are required');
    }

    $receivedSignals = [];
    $finishReasons = [];
    $crawler = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->depth(0)
        ->concurrency(1)
        ->onFinished(function (FinishReason $reason) use (&$finishReasons) {
            $finishReasons[] = $reason;
        })
        ->onCrawled(function () {
            posix_kill(getmypid(), SIGINT);
            posix_kill(getmypid(), SIGTERM);
        });

    $interruptHandler = function (int $signal) use ($crawler, &$receivedSignals) {
        $receivedSignals[] = $signal;

        pcntl_signal(SIGTERM, SIG_IGN);

        expect($crawler->start())->toBe(FinishReason::Completed);
    };
    $terminateHandler = function (int $signal) use (&$receivedSignals) {
        $receivedSignals[] = $signal;
    };
    pcntl_signal(SIGINT, $interruptHandler);
    pcntl_signal(SIGTERM, $terminateHandler);

    $reason = $crawler->start();

    expect($receivedSignals)->toBe([SIGINT, SIGTERM]);
    expect($reason)->toBe(FinishReason::Interrupted);
    expect($finishReasons)->toBe([FinishReason::Interrupted, FinishReason::Completed]);
    expect(pcntl_signal_get_handler(SIGINT))->toBe($interruptHandler);
    expect(pcntl_signal_get_handler(SIGTERM))->toBe(SIG_IGN);

    expect($crawler->start())->toBe(FinishReason::Completed);
    expect($receivedSignals)->toBe([SIGINT, SIGTERM]);
});

it('restores the application handler after nesting crawls on the same instance', function () {
    if (! extension_loaded('pcntl') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl and posix extensions are required');
    }

    $receivedSignals = [];
    $handler = function (int $signal) use (&$receivedSignals) {
        $receivedSignals[] = $signal;
    };
    pcntl_signal(SIGTERM, $handler);

    $crawler = Crawler::create('https://example.com')
        ->fake(fullSiteFakes())
        ->depth(0)
        ->onCrawled(function () use (&$crawler, &$receivedSignals) {
            expect($crawler->start())->toBe(FinishReason::Completed);

            posix_kill(getmypid(), SIGTERM);

            expect($receivedSignals)->toBeEmpty();
        });

    expect($crawler->start())->toBe(FinishReason::Interrupted);
    expect($receivedSignals)->toBe([SIGTERM]);
    expect(pcntl_signal_get_handler(SIGTERM))->toBe($handler);
});
