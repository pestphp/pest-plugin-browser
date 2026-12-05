<?php

declare(strict_types=1);

namespace Pest\Browser\Subscribers;

use Pest\Browser\Plugin;
use PHPUnit\Event\TestSuite\Filtered;
use PHPUnit\Event\TestSuite\FilteredSubscriber;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
final readonly class StartPlaywrightAfterFiltering implements FilteredSubscriber
{
    /**
     * Starts Playwright when a browser test is left after filtering (e.g. `--group`, `--filter`).
     */
    public function notify(Filtered $event): void
    {
        Plugin::startPlaywrightIfAnyBrowserTest($event->testSuite()->tests());
    }
}
