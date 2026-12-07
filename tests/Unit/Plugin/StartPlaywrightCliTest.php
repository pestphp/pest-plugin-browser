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
        '--no-configuration',
        '--colors=never',
        'tests-examples/PlaywrightStartupTest.php',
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
