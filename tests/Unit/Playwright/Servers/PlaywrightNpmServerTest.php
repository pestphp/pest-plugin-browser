<?php

declare(strict_types=1);

use Pest\Browser\Playwright\Servers\AlreadyStartedPlaywrightServer;
use Pest\Browser\Playwright\Servers\PlaywrightNpmServer;
use Pest\Browser\Support\PackageJsonDirectory;
use Pest\Browser\Support\Port;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

it('stops the node process it started instead of leaving it behind', function (): void {
    $port = Port::find();

    $server = PlaywrightNpmServer::create(
        PackageJsonDirectory::find(),
        '.'.DIRECTORY_SEPARATOR.'node_modules'.DIRECTORY_SEPARATOR.'.bin'.DIRECTORY_SEPARATOR.'playwright run-server --host %s --port %d --mode launchServer',
        '127.0.0.1',
        $port,
        'Listening on',
    );

    $previousStateFile = getenv('PEST_BROWSER_STATE_FILE');
    putenv('PEST_BROWSER_STATE_FILE='.sys_get_temp_dir().'/pest-browser-state-'.bin2hex(random_bytes(8)).'.json');

    try {
        $server->start();
        $pid = (int) new ReflectionProperty($server, 'systemProcess')->getValue($server)->getPid();
        $commandLine = str_replace("\0", ' ', (string) file_get_contents("/proc/{$pid}/cmdline"));

        expect($commandLine)->toStartWith('node ')
            ->and($commandLine)->toContain("--port {$port}");
    } finally {
        try {
            $server->stop();
        } finally {
            AlreadyStartedPlaywrightServer::markAsStopped();
            putenv($previousStateFile === false ? 'PEST_BROWSER_STATE_FILE' : 'PEST_BROWSER_STATE_FILE='.$previousStateFile);
        }
    }

    $survivors = [];

    foreach (glob('/proc/[0-9]*', GLOB_NOSORT) ?: [] as $directory) {
        $candidate = str_replace("\0", ' ', (string) @file_get_contents($directory.'/cmdline'));

        if (str_contains($candidate, "run-server --host 127.0.0.1 --port {$port} ")) {
            $survivors[] = basename($directory);
        }
    }

    expect($survivors)->toBe([]);
})->skipOnWindows()->skipOnMac();

it('persists the state file when it starts and removes it when it stops', function (): void {
    $port = Port::find();

    $server = PlaywrightNpmServer::create(
        PackageJsonDirectory::find(),
        '.'.DIRECTORY_SEPARATOR.'node_modules'.DIRECTORY_SEPARATOR.'.bin'.DIRECTORY_SEPARATOR.'playwright run-server --host %s --port %d --mode launchServer',
        '127.0.0.1',
        $port,
        'Listening on',
    );

    $previousStateFile = getenv('PEST_BROWSER_STATE_FILE');
    $stateFile = sys_get_temp_dir().'/pest-browser-state-'.bin2hex(random_bytes(8)).'.json';
    putenv('PEST_BROWSER_STATE_FILE='.$stateFile);

    try {
        $server->start();

        expect(AlreadyStartedPlaywrightServer::fromPersisted()->port)->toBe($port);

        $server->stop();

        expect(file_exists($stateFile))->toBeFalse();
    } finally {
        $server->stop();
        putenv($previousStateFile === false ? 'PEST_BROWSER_STATE_FILE' : 'PEST_BROWSER_STATE_FILE='.$previousStateFile);
    }
})->skipOnWindows();

it('stops Playwright when the PHP process receives SIGTERM', function (): void {
    $root = dirname(__DIR__, 4);
    $stateFile = sys_get_temp_dir().'/pest-browser-state-'.bin2hex(random_bytes(8)).'.json';
    $port = Port::find();
    $process = new Process([
        PHP_BINARY,
        '-r',
        <<<'PHP'
            require $argv[1].'/vendor/autoload.php';
            $server = \Pest\Browser\Playwright\Servers\PlaywrightNpmServer::create(
                $argv[1],
                './node_modules/.bin/playwright run-server --host %s --port %d --mode launchServer',
                '127.0.0.1',
                (int) $argv[2],
                'Listening on',
            );
            $server->start();
            $process = new ReflectionProperty($server, 'systemProcess')->getValue($server);
            echo $process->getPid().PHP_EOL;
            sleep(30);
            PHP,
        $root,
        (string) $port,
    ], $root, ['PEST_BROWSER_STATE_FILE' => $stateFile], timeout: 15);

    $serverPid = null;
    try {
        $process->start();
        expect($process->waitUntil(static fn (string $type, string $output): bool => $type === Process::OUT && ctype_digit(trim($output))))->toBeTrue();
        $serverPid = (int) trim($process->getOutput());
        expect($serverPid)->toBeGreaterThan(1);
        $process->signal(SIGTERM);

        try {
            $process->wait();
        } catch (ProcessSignaledException $exception) {
            expect($exception->getSignal())->toBe(SIGTERM);
        }

        $connection = @fsockopen('127.0.0.1', $port, timeout: 1);
        if (is_resource($connection)) {
            fclose($connection);
        }

        expect($connection)->toBeFalse()
            ->and(is_file($stateFile))->toBeFalse();
    } finally {
        $process->stop(0);
        if ($serverPid !== null && $serverPid > 1) {
            posix_kill($serverPid, SIGKILL);
        }
        if (is_file($stateFile)) {
            unlink($stateFile);
        }
    }
})->skipOnWindows()->skip(! function_exists('pcntl_signal_get_handler') || ! function_exists('posix_kill'));
