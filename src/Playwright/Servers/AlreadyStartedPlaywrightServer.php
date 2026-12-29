<?php

declare(strict_types=1);

namespace Pest\Browser\Playwright\Servers;

use JsonException;
use Pest\Browser\Contracts\PlaywrightServer;
use Pest\Plugins\Parallel;
use RuntimeException;

/**
 * @internal
 */
final readonly class AlreadyStartedPlaywrightServer implements PlaywrightServer
{
    /**
     * The name of the global that hands the running server to the parallel workers.
     */
    private const string PARALLEL_SERVER_GLOBAL = 'BROWSER_SERVER';

    /**
     * Creates a new already started playwright server instance.
     */
    public function __construct(
        public string $host,
        public int $port,
    ) {
        //
    }

    /**
     * Creates a new instance of the Playwright server with the persisted host and port.
     *
     * @throws JsonException
     */
    public static function fromPersisted(): self
    {
        $stateFile = self::stateFile();

        $data = $stateFile === null
            ? Parallel::getGlobal(self::PARALLEL_SERVER_GLOBAL)
            : file_get_contents($stateFile);

        if (! is_string($data)) {
            throw new RuntimeException('Could not read the persisted Playwright server data.');
        }

        // @phpstan-ignore-next-line
        ['host' => $host, 'port' => $port] = json_decode($data, true, 512, JSON_THROW_ON_ERROR);

        assert(is_string($host) && is_numeric($port), 'Invalid Playwright server data persisted.');

        return new self($host, (int) $port);
    }

    /**
     * Persists the Playwright server instance with the given host and port
     * as already started; this is useful for scenarios where the server is
     * already running and you want to connect to it as if it were started.
     *
     * @throws JsonException
     */
    public static function persist(string $host, int $port): void
    {
        $data = json_encode([
            'host' => $host,
            'port' => $port,
        ], JSON_THROW_ON_ERROR);

        $stateFile = self::stateFile();

        if ($stateFile === null) {
            Parallel::setGlobal(self::PARALLEL_SERVER_GLOBAL, $data);

            return;
        }

        if (! file_exists(dirname($stateFile))) {
            mkdir(dirname($stateFile), 0755, true);
        }

        file_put_contents($stateFile, $data);
    }

    /**
     * Marks the Playwright server a stopped by removing the persisted state file, if there is one.
     */
    public static function markAsStopped(): void
    {
        $stateFile = self::stateFile();

        if ($stateFile !== null) {
            @unlink($stateFile);
        }
    }

    /**
     * Starts the process until the given "output" condition is met.
     */
    public function start(): void
    {
        //
    }

    /**
     * Stops the process if it is running.
     */
    public function stop(): void
    {
        //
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
     */
    public function url(): string
    {
        return sprintf('%s:%d', $this->host, $this->port);
    }

    /**
     * Returns the state file set in "PEST_BROWSER_STATE_FILE", if any. Without one, the server
     * travels in the environment of the workers, which belongs to a single test run: neither a run
     * beside this one nor a run started inside of it can overwrite or remove what they read.
     */
    private static function stateFile(): ?string
    {
        $path = getenv('PEST_BROWSER_STATE_FILE');

        return is_string($path) && $path !== '' ? $path : null;
    }
}
