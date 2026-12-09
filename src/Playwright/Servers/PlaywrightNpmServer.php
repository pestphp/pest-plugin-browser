<?php

declare(strict_types=1);

namespace Pest\Browser\Playwright\Servers;

use Closure;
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

    private ?Closure $sigtermHandler = null;

    private bool $asyncSignals = false;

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
        $this->systemProcess = SystemProcess::fromShellCommandline($this->execPrefix().sprintf(
            $this->command,
            $this->host,
            $this->port,
        ), $this->baseDirectory, [
            'APP_URL' => sprintf('http://%s:%d', $this->host, $this->port),
        ]);

        $this->systemProcess->setTimeout(0);

        $this->systemProcess->start();
        $this->registerSigtermHandler();

        $this->systemProcess->waitUntil(
            fn (string $type, string $output): bool => str_contains($output, $this->until)
        );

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
        $this->restoreSigtermHandler();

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

    private function registerSigtermHandler(): void
    {
        if (! function_exists('pcntl_signal_get_handler') || ! function_exists('posix_kill')
            || pcntl_signal_get_handler(SIGTERM) !== SIG_DFL) {
            return;
        }

        $handler = function (): void {
            try {
                $this->stop();
            } finally {
                posix_kill((int) getmypid(), SIGTERM);
            }
        };

        if (pcntl_signal(SIGTERM, $handler)) {
            $this->sigtermHandler = $handler;
            $this->asyncSignals = pcntl_async_signals(true);
        }
    }

    private function restoreSigtermHandler(): void
    {
        if (! $this->sigtermHandler instanceof \Closure) {
            return;
        }

        if (pcntl_signal_get_handler(SIGTERM) === $this->sigtermHandler) {
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_async_signals($this->asyncSignals);
        }

        $this->sigtermHandler = null;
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
