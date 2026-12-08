<?php

declare(strict_types=1);

namespace Pest\Browser\Subscribers;

use Pest\Browser\Plugin;
use Pest\Plugins\Only;
use PHPUnit\Event\TestSuite\Loaded;
use PHPUnit\Event\TestSuite\LoadedSubscriber;
use PHPUnit\TextUI\Configuration\Registry;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
final readonly class StartPlaywrightAfterLoading implements LoadedSubscriber
{
    /**
     * Starts Playwright when the loaded test suite has a browser test and won't be filtered.
     *
     * A filtered test suite is handled by StartPlaywrightAfterFiltering instead, as the "Filtered"
     * event is only emitted when the test suite is filtered.
     */
    public function notify(Loaded $event): void
    {
        if ($this->willBeFiltered()) {
            return;
        }

        Plugin::startPlaywrightIfAnyBrowserTest($event->testSuite()->tests());
    }

    /**
     * Determines whether the test suite will be filtered, using the same conditions as Pest's TestSuiteFilterProcessor.
     */
    private function willBeFiltered(): bool
    {
        $configuration = Registry::get();

        return $configuration->hasFilter()
            || $configuration->hasGroups()
            || $configuration->hasExcludeGroups()
            || $configuration->hasExcludeFilter()
            || $configuration->hasTestsCovering()
            || $configuration->hasTestsUsing()
            || Only::isEnabled();
    }
}
