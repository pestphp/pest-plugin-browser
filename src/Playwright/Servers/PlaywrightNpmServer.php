<?php

declare(strict_types=1);

namespace Pest\Browser\Playwright\Servers;

use Pest\Browser\Contracts\PlaywrightServer;
use Pest\Browser\Exceptions\PlaywrightNotInstalledException;
use Pest\Browser\Exceptions\PlaywrightOutdatedException;
use Pest\Browser\Playwright\Playwright;
use RuntimeException;
use Symfony\Component\Process\Process as SystemProcess;

/**
 * @internal
 *
 * @codeCoverageIgnore This class is used at plugin level to manage processes.
 */
final class PlaywrightNpmServer implements PlaywrightServer
{
    /**
     * The playwright version required to run this server.
     */
    private const string PLAYWRIGHT_VERSION = '1.63.0';

    /**
     * The underlying process instance, if any.
     */
    private ?SystemProcess $systemProcess = null;

    /**
     * Whether this process wrote the state file that the parallel workers read.
     */
    private bool $persistedStateFile = false;

    /**
     * Creates a new playwright npm server instance.
     */
    private function __construct(
        public readonly string $baseDirectory,
        public readonly string $command,
        public readonly string $host,
        public readonly int $port,
        public readonly string $until,
    ) {
        //
    }

    /**
     * Creates a new playwright npm server instance with the given parameters.
     */
    public static function create(string $baseDirectory, string $command, string $host, int $port, string $until): self
    {
        return new self(
            $baseDirectory, $command, $host, $port, $until
        );
    }

    /**
     * Starts the process until the given "output" condition is met.
     */
    public function start(): void
    {
        if ($this->isRunning()) {
            return;
        }

        // `exec` makes the shell replace itself with node, so stop() signals the
        // server itself. Without it, PHP's `sh -c` wrapper receives the signal and
        // node is re-parented to PID 1 together with the browsers it launched.
        $command = $this->execPrefix().sprintf(
            $this->command,
            $this->host,
            $this->port,
        );

        // A pipe's output is lost when the server process dies; a file is not.
        $log = getenv('PEST_BROWSER_SERVER_LOG');
        $log = is_string($log) && $log !== '' ? $log : null;
        $offset = 0;

        if ($log !== null) {
            $log = $this->resolveLogPath($log);

            $command .= ' >> '.escapeshellarg($log).' 2>&1';

            clearstatcache(true, $log);
            $offset = is_file($log) ? (int) filesize($log) : 0;
        }

        $this->systemProcess = SystemProcess::fromShellCommandline($command, $this->baseDirectory, [
            'APP_URL' => sprintf('http://%s:%d', $this->host, $this->port),
        ]);

        $this->systemProcess->setTimeout(0);

        $this->systemProcess->start();

        if ($log === null) {
            $this->systemProcess->waitUntil(
                fn (string $type, string $output): bool => str_contains($output, $this->until)
            );
        } else {
            while ($this->isRunning()) {
                $this->systemProcess->checkTimeout();

                $written = is_file($log) ? file_get_contents($log, false, null, $offset) : false;

                if (is_string($written) && preg_match('/'.preg_quote($this->until, '/').'.*:'.$this->port.'\b/', $written) === 1) {
                    break;
                }

                usleep(10_000);
            }
        }

        for ($i = 0; $i < 10; $i++) {
            if ($this->systemProcess->isRunning() === false) {
                break;
            }

            $this->systemProcess->checkTimeout();
            usleep(10_000);
        }

        if ($this->isRunning() === false) {
            self::ensurePlaywrightIsInstalledAndVersionIsSupported();

            throw new PlaywrightNotInstalledException();
        }

        AlreadyStartedPlaywrightServer::persist(
            $this->host,
            $this->port,
        );

        $this->persistedStateFile = true;
    }

    /**
     * Stops the process if it is running.
     */
    public function stop(): void
    {
        if ($this->systemProcess instanceof SystemProcess && $this->isRunning()) {
            // Give node a moment to close its browsers on SIGTERM before Symfony
            // escalates to SIGKILL; the browsers exit on their own once node is gone.
            $this->systemProcess->stop(timeout: 2.0);
        }

        $this->systemProcess = null;

        if ($this->persistedStateFile) {
            AlreadyStartedPlaywrightServer::markAsStopped();

            $this->persistedStateFile = false;
        }
    }

    /**
     * Flushes the process.
     */
    public function flush(): void
    {
        //
    }

    /**
     * Returns the URL of the process.
     *
     * @throws RuntimeException If the process has not been started yet or has stopped unexpectedly.
     */
    public function url(): string
    {
        if (! $this->isRunning()) {
            throw new RuntimeException(
                sprintf('The process with arguments [%s] is not running or has stopped unexpectedly.', json_encode([
                    'baseDirectory' => $this->baseDirectory,
                    'command' => $this->command,
                    'host' => $this->host,
                    'port' => $this->port,
                    'until' => $this->until,
                ]),
                ));
        }

        return sprintf('%s:%d', $this->host, $this->port);
    }

    /**
     * Resolves the given log path against the server directory, unless it is absolute.
     */
    private function resolveLogPath(string $log): string
    {
        if (str_starts_with($log, '/') || str_starts_with($log, '\\\\') || (mb_strlen($log) > 1 && ctype_alpha($log[0]) && $log[1] === ':')) {
            return $log;
        }

        return $this->baseDirectory.DIRECTORY_SEPARATOR.$log;
    }

    /**
     * Ensures that Playwright is installed and the version is supported.
     *
     * @throws PlaywrightNotInstalledException
     */
    private function ensurePlaywrightIsInstalledAndVersionIsSupported(): void
    {
        $process = SystemProcess::fromShellCommandline(
            '.'.DIRECTORY_SEPARATOR.'node_modules'.DIRECTORY_SEPARATOR.'.bin'.DIRECTORY_SEPARATOR.'playwright run-server --version',
            $this->baseDirectory,
        );

        $process->run();

        if (! $process->isSuccessful()) {
            throw new PlaywrightNotInstalledException();
        }

        $output = $process->getOutput();

        // check if the output matches the required version
        if (in_array(preg_match('/^Version\s+(\d+\.\d+\.\d+)/', $output, $matches), [0, false], true) || ! isset($matches[1])) {
            throw new PlaywrightNotInstalledException();
        }

        $version = $matches[1];

        if (version_compare($version, self::PLAYWRIGHT_VERSION, '<')) {
            throw new PlaywrightOutdatedException();
        }
    }

    /**
     * The shell prefix that hands the process its own PID (POSIX only).
     */
    private function execPrefix(): string
    {
        return DIRECTORY_SEPARATOR === '/' ? 'exec ' : '';
    }

    /**
     * Checks
     */
    private function isRunning(): bool
    {
        return $this->systemProcess instanceof SystemProcess
            && $this->systemProcess->isRunning();
    }
}
