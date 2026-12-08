<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * @param  list<string>  $arguments
 */
function runPlaywrightStartupFixture(array $arguments): Process
{
    $process = new Process([
        PHP_BINARY,
        __DIR__.'/../../../vendor/bin/pest',
        '--configuration=tests-examples/playwright-startup.xml',
        '--colors=never',
        ...$arguments,
    ], dirname(__DIR__, 3), [
        'PARATEST' => false,
        'TEST_TOKEN' => false,
        'UNIQUE_TEST_TOKEN' => false,
    ], timeout: 30);

    $process->run();

    return $process;
}

it('lists browser tests without starting playwright', function (?string $filter): void {
    $process = runPlaywrightStartupFixture([
        '--list-tests',
        ...($filter === null ? [] : ['--filter='.$filter]),
    ]);

    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->toContain('cli_browser_test');

    if ($filter === null) {
        expect($process->getOutput())->toContain('cli_plain_test');
    } else {
        expect($process->getOutput())->not->toContain('cli_plain_test');
    }
})->with([
    'all tests' => [null],
    'filtered to a browser test' => ['cli browser test'],
]);

it('runs list-only commands without starting playwright', function (string $option, string $expected): void {
    $process = runPlaywrightStartupFixture([$option]);

    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->toContain($expected);
})->with([
    'groups' => ['--list-groups', 'cli-browser'],
    'suites' => ['--list-suites', 'playwright-startup'],
    'test files' => ['--list-test-files', 'Available test files:'],
    'test IDs' => ['--list-test-ids', 'cli_browser_test'],
]);

it('lists browser tests as XML without starting playwright', function (bool $filtered): void {
    $file = tempnam(sys_get_temp_dir(), 'pest-browser-list-');
    assert($file !== false);

    try {
        $arguments = $filtered
            ? ['--list-tests-xml='.$file, '--filter=cli browser test']
            : ['--list-tests-xml', $file];
        $process = runPlaywrightStartupFixture($arguments);

        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());

        $xml = file_get_contents($file);

        expect($xml)->toContain('cli_browser_test');

        if ($filtered) {
            expect($xml)->not->toContain('cli_plain_test');
        } else {
            expect($xml)->toContain('cli_plain_test');
        }
    } finally {
        unlink($file);
    }
})->with([
    'all tests' => [false],
    'filtered to a browser test' => [true],
]);

it('detects a pest browser test after regular phpunit tests with filename properties', function (array $arguments): void {
    $process = runPlaywrightStartupFixture($arguments);
    $output = $process->getOutput().$process->getErrorOutput();

    expect($process->getExitCode())->toBe(1, $output)
        ->and($output)->toContain('Playwright startup was attempted')
        ->not->toContain('Exception in third-party event subscriber');
})->with([
    'unfiltered run' => [[]],
    'filtered run' => [['--filter=NonStaticFilenameTest|cli browser test']],
]);

it('only starts playwright when a filtered run selects a browser test', function (array $arguments): void {
    $process = runPlaywrightStartupFixture([...$arguments, '--filter=cli plain test']);

    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->toContain('1 passed');

    $process = runPlaywrightStartupFixture([...$arguments, '--filter=cli browser test']);

    expect($process->getExitCode())->toBe(1, $process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput().$process->getErrorOutput())->toContain('Playwright startup was attempted');
})->with([
    'serial' => [[]],
    'parallel' => [['--parallel', '--processes=2']],
]);
