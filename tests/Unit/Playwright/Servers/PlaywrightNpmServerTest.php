<?php

declare(strict_types=1);

use Pest\Browser\Playwright\Servers\AlreadyStartedPlaywrightServer;
use Pest\Browser\Playwright\Servers\PlaywrightNpmServer;
use Pest\Browser\Support\PackageJsonDirectory;
use Pest\Browser\Support\Port;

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

it('appends the server output to PEST_BROWSER_SERVER_LOG when that file is named', function (): void {
    $log = sys_get_temp_dir().'/pest-browser-server-'.bin2hex(random_bytes(8)).'.log';
    $stateFile = sys_get_temp_dir().'/pest-browser-state-'.bin2hex(random_bytes(8)).'.json';

    $server = PlaywrightNpmServer::create(
        sys_get_temp_dir(),
        escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('echo "Listening on\n"; sleep(30);'),
        '127.0.0.1',
        0,
        'Listening on',
    );

    $previousLog = getenv('PEST_BROWSER_SERVER_LOG');
    $previousStateFile = getenv('PEST_BROWSER_STATE_FILE');
    putenv('PEST_BROWSER_SERVER_LOG='.$log);
    putenv('PEST_BROWSER_STATE_FILE='.$stateFile);

    try {
        $server->start();

        expect(file_get_contents($log))->toContain('Listening on')
            ->and($server->url())->toBe('127.0.0.1:0');
    } finally {
        $server->stop();
        @unlink($log);
        putenv($previousLog === false ? 'PEST_BROWSER_SERVER_LOG' : 'PEST_BROWSER_SERVER_LOG='.$previousLog);
        putenv($previousStateFile === false ? 'PEST_BROWSER_STATE_FILE' : 'PEST_BROWSER_STATE_FILE='.$previousStateFile);
    }
});
