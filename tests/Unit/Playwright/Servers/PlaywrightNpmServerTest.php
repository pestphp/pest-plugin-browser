<?php

declare(strict_types=1);

use Pest\Browser\Exceptions\PlaywrightNotInstalledException;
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
        escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('echo "Listening on ws://127.0.0.1:0/\n"; sleep(30);'),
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

it('resolves a relative PEST_BROWSER_SERVER_LOG path against the server directory', function (): void {
    $baseDirectory = sys_get_temp_dir().'/pest-browser-base-'.bin2hex(random_bytes(8));
    $cwd = sys_get_temp_dir().'/pest-browser-cwd-'.bin2hex(random_bytes(8));
    mkdir($baseDirectory);
    mkdir($cwd);

    $relativeLog = 'pest-browser-server-'.bin2hex(random_bytes(8)).'.log';
    $expectedLog = $baseDirectory.DIRECTORY_SEPARATOR.$relativeLog;
    $stateFile = sys_get_temp_dir().'/pest-browser-state-'.bin2hex(random_bytes(8)).'.json';

    $server = PlaywrightNpmServer::create(
        $baseDirectory,
        escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('echo "Listening on ws://127.0.0.1:0/\n"; sleep(30);'),
        '127.0.0.1',
        0,
        'Listening on',
    );

    $previousLog = getenv('PEST_BROWSER_SERVER_LOG');
    $previousStateFile = getenv('PEST_BROWSER_STATE_FILE');
    $previousCwd = getcwd();
    putenv('PEST_BROWSER_SERVER_LOG='.$relativeLog);
    putenv('PEST_BROWSER_STATE_FILE='.$stateFile);

    try {
        chdir($cwd);
        $server->start();

        expect(file_get_contents($expectedLog))->toContain('Listening on')
            ->and(is_file($cwd.DIRECTORY_SEPARATOR.$relativeLog))->toBeFalse()
            ->and($server->url())->toBe('127.0.0.1:0');
    } finally {
        $server->stop();
        chdir($previousCwd);
        @unlink($expectedLog);
        @unlink($cwd.DIRECTORY_SEPARATOR.$relativeLog);
        @rmdir($baseDirectory);
        @rmdir($cwd);
        putenv($previousLog === false ? 'PEST_BROWSER_SERVER_LOG' : 'PEST_BROWSER_SERVER_LOG='.$previousLog);
        putenv($previousStateFile === false ? 'PEST_BROWSER_STATE_FILE' : 'PEST_BROWSER_STATE_FILE='.$previousStateFile);
    }
});

it('keeps absolute PEST_BROWSER_SERVER_LOG paths', function (string $log): void {
    $server = PlaywrightNpmServer::create('/base', 'node', '127.0.0.1', 0, 'Listening on');

    expect(new ReflectionMethod($server, 'resolveLogPath')->invoke($server, $log))->toBe($log);
})->with([
    '/var/log/pest.log',
    'C:\\logs\\pest.log',
    '\\\\server\\share\\pest.log',
]);

it('ignores the ready line of another process sharing the log', function (): void {
    $log = sys_get_temp_dir().'/pest-browser-server-'.bin2hex(random_bytes(8)).'.log';
    $stateFile = sys_get_temp_dir().'/pest-browser-state-'.bin2hex(random_bytes(8)).'.json';

    $other = Symfony\Component\Process\Process::fromShellCommandline('exec sh -c '.escapeshellarg('sleep 0.2; echo Listening on ws://127.0.0.1:1/; sleep 30').' >> '.escapeshellarg($log));
    $other->start();

    $server = PlaywrightNpmServer::create(
        sys_get_temp_dir(),
        'sh -c '.escapeshellarg('sleep 1'),
        '127.0.0.1',
        2,
        'Listening on',
    );

    $previousLog = getenv('PEST_BROWSER_SERVER_LOG');
    $previousStateFile = getenv('PEST_BROWSER_STATE_FILE');
    putenv('PEST_BROWSER_SERVER_LOG='.$log);
    putenv('PEST_BROWSER_STATE_FILE='.$stateFile);

    try {
        expect(fn () => $server->start())->toThrow(PlaywrightNotInstalledException::class)
            ->and(file_get_contents($log))->toContain('Listening on ws://127.0.0.1:1/')
            ->and(file_exists($stateFile))->toBeFalse();
    } finally {
        $other->stop(0);
        $server->stop();
        @unlink($log);
        @unlink($stateFile);
        putenv($previousLog === false ? 'PEST_BROWSER_SERVER_LOG' : 'PEST_BROWSER_SERVER_LOG='.$previousLog);
        putenv($previousStateFile === false ? 'PEST_BROWSER_STATE_FILE' : 'PEST_BROWSER_STATE_FILE='.$previousStateFile);
    }
})->skipOnWindows();

it('fails when the child prints the ready line and then exits', function (): void {
    $log = sys_get_temp_dir().'/pest-browser-server-'.bin2hex(random_bytes(8)).'.log';
    $stateFile = sys_get_temp_dir().'/pest-browser-state-'.bin2hex(random_bytes(8)).'.json';

    $server = PlaywrightNpmServer::create(
        sys_get_temp_dir(),
        'sh -c '.escapeshellarg('echo Listening on; exit 7'),
        '127.0.0.1',
        0,
        'Listening on',
    );

    $previousLog = getenv('PEST_BROWSER_SERVER_LOG');
    $previousStateFile = getenv('PEST_BROWSER_STATE_FILE');
    putenv('PEST_BROWSER_SERVER_LOG='.$log);
    putenv('PEST_BROWSER_STATE_FILE='.$stateFile);

    try {
        $exception = null;

        try {
            $server->start();
        } catch (PlaywrightNotInstalledException $e) {
            $exception = $e;
        }

        $process = new ReflectionProperty($server, 'systemProcess')->getValue($server);

        if ($process instanceof Symfony\Component\Process\Process) {
            $process->setTimeout(5);
            $process->wait();
        }

        expect($exception)->toBeInstanceOf(PlaywrightNotInstalledException::class);
        expect(file_exists($stateFile))->toBeFalse()
            ->and(file_get_contents($log))->toContain('Listening on');
    } finally {
        $server->stop();
        @unlink($log);
        @unlink($stateFile);
        putenv($previousLog === false ? 'PEST_BROWSER_SERVER_LOG' : 'PEST_BROWSER_SERVER_LOG='.$previousLog);
        putenv($previousStateFile === false ? 'PEST_BROWSER_STATE_FILE' : 'PEST_BROWSER_STATE_FILE='.$previousStateFile);
    }
})->skipOnWindows();
