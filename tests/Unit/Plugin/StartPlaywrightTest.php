<?php

declare(strict_types=1);

use Pest\Browser\Filters\UsesBrowserTestCaseMethodFilter;
use Pest\Browser\Plugin;
use Pest\Factories\TestCaseMethodFactory;
use Pest\TestSuite;
use PHPUnit\Event\Code\TestCollection;

beforeEach(function (): void {
    $this->originalBooted = Plugin::$booted;
    $this->originalServer = $_SERVER;

    Plugin::$booted = false;

    // This suite runs in parallel: act as the main process, the only one that starts Playwright.
    unset($_SERVER['PARATEST']);
});

afterEach(function (): void {
    Plugin::$booted = $this->originalBooted;

    $_SERVER = $this->originalServer;
});

it('does not start playwright while the tests are collected', function (): void {
    $testSuite = TestSuite::getInstance();

    $browserTest = new TestCaseMethodFactory(
        implode(DIRECTORY_SEPARATOR, [$testSuite->rootPath, $testSuite->testPath, 'Browser', 'ExampleTest.php']),
        null,
    );

    expect(new UsesBrowserTestCaseMethodFilter()->accept($browserTest))->toBeTrue()
        ->and(Plugin::$booted)->toBeFalse();
});

it('does not start playwright when none of the tests to run is a browser test', function (): void {
    Plugin::startPlaywrightIfAnyBrowserTest(TestCollection::fromArray([$this->valueObjectForEvents()]));

    expect(Plugin::$booted)->toBeFalse();
});
