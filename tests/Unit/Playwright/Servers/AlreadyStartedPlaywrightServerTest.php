<?php

declare(strict_types=1);

use Pest\Browser\Playwright\Servers\AlreadyStartedPlaywrightServer;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->originalServer = $_SERVER;
    $this->originalEnvironment = $_ENV;

    // This suite runs in parallel: the worker running this test already holds the server of its own run.
    unset($_SERVER['PEST_PARALLEL_GLOBAL_BROWSER_SERVER']);
});

afterEach(function (): void {
    putenv('PEST_BROWSER_STATE_FILE');

    $_SERVER = $this->originalServer;
    $_ENV = $this->originalEnvironment;
});

/**
 * Runs the code in a process that inherits the environment of this one, as a worker and a nested run do.
 *
 * @param  array<string, false>  $environment
 */
function runInProcess(string $code, array $environment = []): string
{
    return new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; '.$code],
        dirname(__DIR__, 4),
        $environment,
    )->mustRun()->getOutput();
}

it('keeps the state of runs with different state files apart', function (): void {
    $first = sys_get_temp_dir().'/pest-browser-state-'.uniqid().'.json';
    $second = sys_get_temp_dir().'/pest-browser-state-'.uniqid().'.json';

    putenv("PEST_BROWSER_STATE_FILE={$first}");
    AlreadyStartedPlaywrightServer::persist('127.0.0.1', 4001);

    putenv("PEST_BROWSER_STATE_FILE={$second}");
    AlreadyStartedPlaywrightServer::persist('127.0.0.1', 4002);
    AlreadyStartedPlaywrightServer::markAsStopped();

    putenv("PEST_BROWSER_STATE_FILE={$first}");
    $restored = AlreadyStartedPlaywrightServer::fromPersisted();
    AlreadyStartedPlaywrightServer::markAsStopped();

    expect($restored->port)->toBe(4001)
        ->and(file_exists($second))->toBeFalse()
        ->and(file_exists($first))->toBeFalse();
});

it('keeps its server when another run in the same checkout starts and stops one', function (array $environment): void {
    $server = AlreadyStartedPlaywrightServer::class;

    AlreadyStartedPlaywrightServer::persist('127.0.0.1', 4001);

    runInProcess("{$server}::persist('127.0.0.1', 4002); {$server}::markAsStopped();", $environment);

    expect(runInProcess("echo {$server}::fromPersisted()->port;"))->toBe('4001');
})->with([
    'beside it' => [['PEST_PARALLEL_GLOBAL_BROWSER_SERVER' => false]],
    'inside of it' => [[]],
]);

it('gives the workers of a nested run the server of that run', function (): void {
    $server = AlreadyStartedPlaywrightServer::class;
    $process = Process::class;
    $worker = var_export([PHP_BINARY, '-r', "require 'vendor/autoload.php'; echo {$server}::fromPersisted()->port;"], true);

    AlreadyStartedPlaywrightServer::persist('127.0.0.1', 4001);

    expect(runInProcess("{$server}::persist('127.0.0.1', 4002); echo new {$process}({$worker})->mustRun()->getOutput();"))
        ->toBe('4002');
});
