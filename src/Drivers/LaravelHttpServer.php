<?php

declare(strict_types=1);

namespace Pest\Browser\Drivers;

use Amp\ByteStream\ReadableResourceStream;
use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\WritableStream;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\Http\Cookie\RequestCookie;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Driver\HttpDriver;
use Amp\Http\Server\Driver\HttpDriverFactory;
use Amp\Http\Server\ErrorHandler;
use Amp\Http\Server\HttpServer as AmpHttpServer;
use Amp\Http\Server\HttpServerStatus;
use Amp\Http\Server\Request as AmpRequest;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Amp\TimeoutCancellation;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\CookieJar;
use Illuminate\Foundation\Testing\Concerns\WithoutExceptionHandlingHandler;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Uri;
use Pest\Browser\Contracts\HttpServer;
use Pest\Browser\Exceptions\ServerNotFoundException;
use Pest\Browser\Execution;
use Pest\Browser\GlobalState;
use Pest\Browser\Playwright\Playwright;
use Psr\Http\Message\UriInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
final class LaravelHttpServer implements HttpServer
{
    /**
     * The default number of seconds `flush()` waits for pending requests to finish.
     */
    public const float DEFAULT_DRAIN_TIMEOUT = 5.0;

    /**
     * The underlying socket server instance, if any.
     */
    private ?AmpHttpServer $socket = null;

    /**
     * The original asset URL, if set.
     */
    private ?string $originalAssetUrl = null;

    /**
     * The last throwable that occurred during the server's execution.
     */
    private ?Throwable $lastThrowable = null;

    /**
     * Active HTTP drivers keyed by client identifier.
     *
     * @var array<int, HttpDriver>
     */
    private array $drivers = [];

    /**
     * The number of requests currently being handled.
     */
    private int $inFlightRequests = 0;

    /**
     * Monotonic counter incremented when clients connect or requests start or finish.
     */
    private int $activityCount = 0;

    /**
     * Incremented when a flush gives up on unfinished requests, so their late results are ignored.
     */
    private int $generation = 0;

    /**
     * Client identifiers of drivers whose pending requests a flush gave up on.
     *
     * @var array<int, true>
     */
    private array $abandonedDrivers = [];

    /**
     * Deferred future resolved once all in-flight requests have completed.
     *
     * @var DeferredFuture<null>|null
     */
    private ?DeferredFuture $drainDeferred = null;

    /**
     * Creates a new laravel http server instance.
     */
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        private readonly float $drainTimeout = self::DEFAULT_DRAIN_TIMEOUT,
    ) {
        //
    }

    /**
     * Destroy the server instance and stop listening for incoming connections.
     */
    public function __destruct()
    {
        // @codeCoverageIgnoreStart
        // $this->stop();
    }

    /**
     * Rewrite the given URL to match the server's canonical host and port.
     */
    public function rewrite(string $url): string
    {
        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            $url = mb_ltrim($url, '/');

            $url = '/'.$url;
        }

        $parts = parse_url($url);
        $queryParameters = [];
        $path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $queryParameters);

        return (string) Uri::of($this->url())
            ->withPath($path)
            ->withQuery($queryParameters);
    }

    /**
     * Start the server and listen for incoming connections.
     */
    public function start(): void
    {
        if ($this->socket instanceof AmpHttpServer) {
            return;
        }

        $logger = new NullLogger();

        // Increase the body size limit beyond Amp's 128-KiB
        // default to prevent deadlocks when reading large
        // JSON payloads in POST, PUT, and PATCH requests.
        //
        // The browser is on the same machine, so compressing a response
        // costs CPU time and saves nothing.
        $this->socket = $server = SocketHttpServer::createForDirectAccess(
            logger: $logger,
            enableCompression: false,
            httpDriverFactory: $this->createTrackingDriverFactory(
                new DefaultHttpDriverFactory(
                    logger: $logger,
                    bodySizeLimit: 64 * 1024 * 1024,
                ),
            ),
        );

        // Amp writes a response's headers and its body as two writes. With
        // Nagle's algorithm on, the body waits for the browser to acknowledge
        // the headers, and the browser delays that acknowledgement.
        $server->expose("{$this->host}:{$this->port}", (new BindContext)->withTcpNoDelay());
        $server->start(
            new ClosureRequestHandler($this->handleRequest(...)),
            new DefaultErrorHandler(),
        );
    }

    /**
     * Stop the server and close all connections.
     */
    public function stop(): void
    {
        // @codeCoverageIgnoreStart
        if ($this->socket instanceof AmpHttpServer) {
            $this->flush();

            if ($this->socket instanceof AmpHttpServer) {
                if (in_array($this->socket->getStatus(), [HttpServerStatus::Starting, HttpServerStatus::Started], true)) {
                    $this->socket->stop();
                }

                $this->socket = null;
                $this->drivers = [];
                $this->abandonedDrivers = [];
            }
        }
    }

    /**
     * Flush pending requests and close all connections.
     *
     * Waits up to the drain timeout. Requests still unfinished by then are abandoned:
     * flush stops waiting, and nothing they do later can reach the next test.
     */
    public function flush(): void
    {
        if (! $this->socket instanceof AmpHttpServer) {
            return;
        }

        $deadline = hrtime(true) + (int) ($this->drainTimeout * 1_000_000_000);

        do {
            $activityBefore = $this->activityCount;

            Execution::instance()->tick();

            $this->waitForInFlightRequests($deadline);

            if ($this->inFlightRequests > 0 || hrtime(true) >= $deadline) {
                $this->abandonPendingRequests();

                break;
            }
        } while ($this->hasPendingDriverRequests() || $this->activityCount !== $activityBefore);

        $this->lastThrowable = null;
    }

    /**
     * Bootstrap the server and set the application URL.
     */
    public function bootstrap(): void
    {
        $this->start();

        config(['cors.paths' => ['*']]);

        if (app()->bound('url')) {
            $urlGenerator = app('url');

            assert($urlGenerator instanceof UrlGenerator);

            $this->setOriginalAssetUrl($urlGenerator->asset(''));
            $urlGenerator->forceScheme('http');
        }

        $this->syncGeneratedUrls();
    }

    /**
     * Get the last throwable that occurred during the server's execution.
     */
    public function lastThrowable(): ?Throwable
    {
        return $this->lastThrowable;
    }

    /**
     * Throws the last throwable if it should be thrown.
     *
     * @throws Throwable
     */
    public function throwLastThrowableIfNeeded(): void
    {
        if (! $this->lastThrowable instanceof Throwable) {
            return;
        }

        $exceptionHandler = app(ExceptionHandler::class);

        if ($exceptionHandler instanceof WithoutExceptionHandlingHandler) {
            $throwable = $this->lastThrowable;
            $this->lastThrowable = null;

            throw $throwable;
        }
    }

    /**
     * Point Laravel's `app.url` and the URL generator's origin at the given URL, so that `route()`,
     * `asset()` and `config('app.url')` stay consistent with the host the browser is navigating to.
     */
    public function syncGeneratedUrls(?string $url = null): void
    {
        if (! $this->socket instanceof AmpHttpServer) {
            return;
        }

        // Guard against being called when the Laravel container is not (yet) bootstrapped,
        // e.g. from a Pest `beforeAll` hook, or between test files in a parallel worker
        // after the previous test's app has been torn down.
        if (! app()->bound('config')) {
            return;
        }

        $url ??= $this->url();

        config(['app.url' => $url]);

        if (app()->bound('url')) {
            $urlGenerator = app('url');

            assert($urlGenerator instanceof UrlGenerator);

            $urlGenerator->setRequest(Request::create($url));
            $urlGenerator->useOrigin($url);
            $urlGenerator->useAssetOrigin($url);
        }
    }

    /**
     * Get the base URL of the server.
     *
     * Uses the host configured with `withHost(...)` when set, so generated links
     * match the host the browser navigates to, and falls back to the bound IP.
     */
    private function url(): string
    {
        if (! $this->socket instanceof AmpHttpServer) {
            throw new ServerNotFoundException('The HTTP server is not running.');
        }

        return sprintf('http://%s:%d', Playwright::host() ?? $this->host, $this->port);
    }

    /**
     * Get the origin (scheme, host and port) the given request URI arrived on.
     */
    private function originOf(UriInterface $uri): string
    {
        if ($uri->getHost() === '') {
            return mb_rtrim($this->url(), '/');
        }

        return sprintf('http://%s:%d', $uri->getHost(), $uri->getPort() ?? $this->port);
    }

    /**
     * Sets the original asset URL.
     */
    private function setOriginalAssetUrl(string $url): void
    {
        // Captured once, before any sync re-points the generator's asset origin at this
        // server. Re-capturing later would record our own origin as the "original" and
        // stop asset rewriting from matching anything.
        $this->originalAssetUrl ??= mb_rtrim($url, '/');
    }

    /**
     * Handle the incoming request and return a response.
     */
    private function handleRequest(AmpRequest $request): Response
    {
        $generation = $this->generation;

        $this->inFlightRequests++;
        $this->activityCount++;

        try {
            return $this->processRequest($request, $generation);
        } finally {
            // A request abandoned by a flush was already dropped from the count.
            if ($generation === $this->generation) {
                $this->inFlightRequests--;
                $this->activityCount++;

                $this->completeDrainIfIdle();
            }
        }
    }

    /**
     * Process the incoming request through Laravel and return a response.
     */
    private function processRequest(AmpRequest $request, int $generation): Response
    {
        GlobalState::flush();

        // A document navigation starts a fresh page lifecycle, so any throwable
        // left by the previous page must go here. Do not clear it when a
        // subrequest succeeds: a stylesheet/script/XHR belongs to the current
        // page and must not erase the exception that made it fail (#324).
        $secFetchDest = mb_strtolower($request->getHeader('sec-fetch-dest') ?? '');
        if ($secFetchDest === 'document'
            || ($secFetchDest === '' && str_contains($request->getHeader('accept') ?? '', 'text/html'))) {
            $this->recordThrowable(null, $generation);
        }

        if (Execution::instance()->isWaiting() === false) {
            Execution::instance()->tick();
        }

        $uri = $request->getUri();
        $path = in_array($uri->getPath(), ['', '0'], true) ? '/' : $uri->getPath();
        $query = $uri->getQuery() ?? ''; // @phpstan-ignore-line
        $fullPath = $path.($query !== '' ? '?'.$query : '');

        // The browser reaches us on the host the test asked for, so trust the
        // request's own origin rather than the globally configured one. This
        // keeps a per-visit `withHost(...)` intact for the page's later
        // fetch/XHR requests, after the global host has been restored.
        $origin = $this->originOf($uri);
        $absoluteUrl = $origin.$fullPath;

        // Keep `route()`, `asset()` and `config('app.url')` aligned with the
        // origin the app is answering on for this request.
        $this->syncGeneratedUrls($origin);

        $filepath = public_path($path);
        if (file_exists($filepath) && ! is_dir($filepath)) {
            return $this->asset($filepath);
        }

        $kernel = app()->make(HttpKernel::class);

        $contentType = $request->getHeader('content-type') ?? '';
        $method = mb_strtoupper($request->getMethod());
        $rawBody = (string) $request->getBody();
        $parameters = [];
        $files = [];
        $uploadPaths = [];
        if ($method !== 'GET' && str_starts_with(mb_strtolower($contentType), 'application/x-www-form-urlencoded')) {
            parse_str($rawBody, $parameters);
        }
        if ($method !== 'GET' && preg_match('/^multipart\/form-data;.*boundary="?([^";]+)"?/i', $contentType, $boundary) === 1) {
            [$parameters, $files, $uploadPaths] = $this->parseMultipartBody($rawBody, $boundary[1]);
        }
        $cookies = array_map(fn (RequestCookie $cookie): string => urldecode($cookie->getValue()), $request->getCookies());
        $cookies = array_merge($cookies, test()->prepareCookiesForRequest()); // @phpstan-ignore-line
        /** @var array<string, string> $serverVariables */
        $serverVariables = test()->serverVariables(); // @phpstan-ignore-line

        $symfonyRequest = Request::create(
            $absoluteUrl,
            $method,
            $parameters,
            $cookies,
            $files,
            $serverVariables,
            $rawBody
        );

        $symfonyRequest->headers->add($request->getHeaders());

        $debug = config('app.debug');

        // The container is reused, so flush stale queued cookies (FPM/Octane start fresh).
        app()->make(CookieJar::class)->flushQueuedCookies();

        $scopedInstances = $this->scopedInstances();

        // However the request ends, so an exception in terminate or in a streamed response cannot keep them.
        try {
            try {
                config(['app.debug' => false]);

                $response = $kernel->handle($laravelRequest = Request::createFromBase($symfonyRequest));
            } catch (Throwable $e) {
                $this->recordThrowable($e, $generation);

                throw $e;
            } finally {
                config(['app.debug' => $debug]);
            }

            $kernel->terminate($laravelRequest, $response);

            if (property_exists($response, 'exception') && $response->exception !== null) {
                assert($response->exception instanceof Throwable);

                $this->recordThrowable($response->exception, $generation);
            }

            $content = $response->getContent();

            if ($content === false) {
                $content = '';
                $level = ob_get_level();
                $capture = static function (string $buffer, int $phase) use (&$content): string {
                    if (($phase & PHP_OUTPUT_HANDLER_CLEAN) === 0) {
                        $content .= $buffer;
                    }

                    return '';
                };

                try {
                    // Three buffers, so the body is still captured after the
                    // callback closes two of them.
                    ob_start($capture);
                    ob_start($capture);
                    ob_start($capture);
                    $response->sendContent();
                } finally {
                    SymfonyResponse::closeOutputBuffers($level, true);
                }
            }
        } finally {
            // Clean every temporary path, including uploads replaced by a later part with the same field name.
            $this->removeUploads($uploadPaths);
            $this->forgetScopedInstancesSince($scopedInstances);
        }

        return new Response(
            $response->getStatusCode(),
            $response->headers->all(), // @phpstan-ignore-line
            $content,
        );
    }

    /**
     * Return an asset response.
     */
    private function asset(string $filepath): Response
    {
        $mimeTypes = new MimeTypes();
        $contentType = $mimeTypes->getMimeTypes(pathinfo($filepath, PATHINFO_EXTENSION));

        $contentType = $contentType[0] ?? 'application/octet-stream';

        if (str_ends_with($filepath, '.js')) {
            $content = file_get_contents($filepath);

            if ($content === false) {
                return new Response(404);
            }

            // The content is sent as a string instead of a stream because a
            // "php://temp" stream is set to non-blocking mode, which makes
            // the event loop deliver the first 8192 bytes chunk only.
            return new Response(200, [
                'Content-Type' => $contentType,
            ], $this->rewriteAssetUrl($content));
        }

        $file = fopen($filepath, 'r');

        if ($file === false) {
            return new Response(404);
        }

        return new Response(200, [
            'Content-Type' => $contentType,
        ], new ReadableResourceStream($file));
    }

    /**
     * Rewrite the asset URL in the given content.
     */
    private function rewriteAssetUrl(string $content): string
    {
        $current = $this->url();

        if ($this->originalAssetUrl === null && app()->bound('config')) {
            $fallback = config('app.url', 'http://localhost');
            $fallback = is_string($fallback) ? $fallback : 'http://localhost';
            $this->originalAssetUrl = mb_rtrim($fallback, '/');

            if (app()->bound('url')) {
                try {
                    $urlGenerator = app('url');
                    assert($urlGenerator instanceof UrlGenerator);
                    $generated = $urlGenerator->asset('');
                    if ($generated !== '') {
                        $this->originalAssetUrl = mb_rtrim($generated, '/');
                    }
                } catch (Throwable) {
                    // Keep fallback.
                }
            }
        }

        if ($this->originalAssetUrl !== null && $this->originalAssetUrl !== $current) {
            $content = str_replace($this->originalAssetUrl, $current, $content);
        }

        $content = (string) preg_replace(
            '#https?://localhost(?::\d+)?#',
            $current,
            $content,
        );

        return str_replace(
            ['https://my-app.test', 'http://my-app.test'],
            $current,
            $content,
        );
    }

    /**
     * Remove the temporary files of the uploads.
     *
     * @param  list<string>  $uploadPaths
     */
    private function removeUploads(array $uploadPaths): void
    {
        foreach ($uploadPaths as $path) {
            @unlink($path);
        }
    }

    /**
     * Puts a file under its field name the way PHP does: `files[]` appends to
     * a list, `files[avatar]` sets a key, and a plain name sets the key.
     *
     * @param  array<string, mixed>  $files
     */
    private function addFile(array &$files, string $name, UploadedFile $file): void
    {
        if (preg_match('/^([^\[]+)((?:\[[^\]]*\])+)$/', $name, $matches) !== 1) {
            $files[$name] = $file;

            return;
        }

        preg_match_all('/\[([^\]]*)\]/', $matches[2], $segments);

        $target = &$files;
        foreach ([$matches[1], ...$segments[1]] as $index => $segment) {
            $isLast = $index === count($segments[1]);

            if ($segment === '') {
                if ($isLast) {
                    $target[] = $file;

                    return;
                }

                $target[] = [];
                $segment = array_key_last($target);
            }

            if ($isLast) {
                $target[$segment] = $file;

                return;
            }

            if (! isset($target[$segment]) || ! is_array($target[$segment])) {
                $target[$segment] = [];
            }

            $target = &$target[$segment];
        }
    }

    /**
     * Get the scoped instances the container holds, keyed by abstract.
     *
     * @return array<object>
     */
    private function scopedInstances(): array
    {
        return (function (): array {
            $abstracts = [];

            foreach ($this->scopedInstances as $scoped) {
                array_push($abstracts, ...($scoped instanceof Closure ? $this->closureReturnTypes($scoped) : [$scoped]));
            }

            return array_intersect_key($this->instances, array_flip(array_filter($abstracts, is_string(...))));
        })->call(app());
    }

    /**
     * Forget the scoped instances resolved while serving a request, as FPM and Octane
     * start each request without them. The ones the test bound before the request,
     * such as a mock, stay bound, like they do with `$this->get()`.
     *
     * @param  array<object>  $before
     */
    private function forgetScopedInstancesSince(array $before): void
    {
        $forgotten = false;

        foreach ($this->scopedInstances() as $abstract => $instance) {
            if (! array_key_exists($abstract, $before) || $before[$abstract] !== $instance) {
                app()->forgetInstance($abstract);

                $forgotten = true;
            }
        }

        // Facades cache what they resolve, so drop those references as well (the queue worker does the same).
        if ($forgotten) {
            Facade::clearResolvedInstances();
        }
    }

    /**
     * Reads a multipart body the way PHP does for a real upload: the fields
     * into the parameters, each file into a temporary file wrapped in an
     * upload in test mode (there is no real upload for `is_uploaded_file()`
     * to recognise here). File names nest as PHP nests them: `files[]` gives
     * a list and `files[avatar]` a keyed array; two parts with the same plain
     * name keep the last file.
     *
     * @return array{0: array<int|string, mixed>, 1: array<string, mixed>, 2: list<string>}
     */
    private function parseMultipartBody(string $body, string $boundary): array
    {
        $fields = '';
        $files = [];
        $uploadPaths = [];

        foreach (explode("--{$boundary}", $body) as $part) {
            // Without '8bit', mbstring re-encodes the part and rewrites non-UTF-8 bytes as "?".
            $part = mb_ltrim($part, "\r\n", '8bit');
            if ($part === '' || str_starts_with($part, '--')) {
                continue;
            }

            [$rawHeaders, $content] = array_pad(explode("\r\n\r\n", $part, 2), 2, '');
            $content = preg_replace('/\r\n$/', '', $content) ?? $content;
            if (preg_match('/;\s*name="([^"]*)"/', $rawHeaders, $name) !== 1) {
                continue;
            }

            if (preg_match('/filename="([^"]*)"/', $rawHeaders, $fileName) === 1) {
                $path = (string) tempnam(sys_get_temp_dir(), 'pest-upload-');
                $uploadPaths[] = $path;
                file_put_contents($path, $content);
                $mimeType = preg_match('/Content-Type:\s*([^\r\n]+)/i', $rawHeaders, $type) === 1 ? mb_trim($type[1]) : null;
                $this->addFile($files, $name[1], new UploadedFile($path, $fileName[1], $mimeType, null, true));

                continue;
            }

            // Encoded then parsed as a query string, so that `items[]` and `a[b]` nest as they would.
            $fields .= ($fields === '' ? '' : '&').rawurlencode($name[1]).'='.rawurlencode($content);
        }

        $parameters = [];
        parse_str($fields, $parameters);

        return [$parameters, $files, $uploadPaths];
    }

    /**
     * Wrap the HTTP driver factory so active drivers and newly accepted clients are tracked.
     */
    private function createTrackingDriverFactory(HttpDriverFactory $factory): HttpDriverFactory
    {
        $onDriverCreated = function (int $clientId, HttpDriver $driver): void {
            $this->drivers[$clientId] = $driver;
            $this->activityCount++;
        };

        $onDriverClosed = function (int $clientId): void {
            unset($this->drivers[$clientId], $this->abandonedDrivers[$clientId]);
        };

        return new readonly class($factory, $onDriverCreated, $onDriverClosed) implements HttpDriverFactory
        {
            /**
             * @param  Closure(int, HttpDriver): void  $onDriverCreated
             * @param  Closure(int): void  $onDriverClosed
             */
            public function __construct(
                private HttpDriverFactory $factory,
                private Closure $onDriverCreated,
                private Closure $onDriverClosed,
            ) {
                //
            }

            public function createHttpDriver(
                RequestHandler $requestHandler,
                ErrorHandler $errorHandler,
                Client $client,
            ): HttpDriver {
                $driver = $this->factory->createHttpDriver($requestHandler, $errorHandler, $client);
                ($this->onDriverCreated)($client->getId(), $driver);

                return new readonly class($driver, $this->onDriverClosed) implements HttpDriver
                {
                    /**
                     * @param  Closure(int): void  $onDriverClosed
                     */
                    public function __construct(
                        private HttpDriver $driver,
                        private Closure $onDriverClosed,
                    ) {
                        //
                    }

                    /**
                     * @return string[]
                     */
                    public function getApplicationLayerProtocols(): array
                    {
                        return $this->driver->getApplicationLayerProtocols();
                    }

                    public function handleClient(
                        Client $client,
                        ReadableStream $readableStream,
                        WritableStream $writableStream,
                    ): void {
                        try {
                            $this->driver->handleClient($client, $readableStream, $writableStream);
                        } finally {
                            ($this->onDriverClosed)($client->getId());
                        }
                    }

                    public function getPendingRequestCount(): int
                    {
                        return $this->driver->getPendingRequestCount();
                    }

                    public function stop(): void
                    {
                        $this->driver->stop();
                    }
                };
            }

            /**
             * @return list<string>
             */
            public function getApplicationLayerProtocols(): array
            {
                return $this->factory->getApplicationLayerProtocols();
            }
        };
    }

    /**
     * Wait until all currently in-flight requests have finished or the deadline passes.
     *
     * @param  int  $deadline  The `hrtime(true)` value, in nanoseconds, to stop waiting at.
     */
    private function waitForInFlightRequests(int $deadline): void
    {
        while ($this->inFlightRequests > 0) {
            $remaining = ($deadline - hrtime(true)) / 1_000_000_000;

            if ($remaining <= 0) {
                return;
            }

            try {
                $this->nextDrainFuture()->await(new TimeoutCancellation($remaining));
            } catch (CancelledException) {
                return;
            }
        }
    }

    /**
     * Stop tracking requests that did not finish before the deadline.
     *
     * Their handlers keep running, but belong to an older generation, so they can no
     * longer set or clear `lastThrowable`, and later flushes do not wait for them again.
     */
    private function abandonPendingRequests(): void
    {
        $abandoned = $this->inFlightRequests > 0;

        foreach ($this->drivers as $clientId => $driver) {
            if ($driver->getPendingRequestCount() > 0) {
                $this->abandonedDrivers[$clientId] = true;
                $abandoned = true;
            }
        }

        if (! $abandoned) {
            return;
        }

        $this->generation++;
        $this->inFlightRequests = 0;
        $this->completeDrainIfIdle();
    }

    /**
     * Resolve the drain future once no requests are in flight.
     */
    private function completeDrainIfIdle(): void
    {
        if ($this->inFlightRequests === 0 && $this->drainDeferred instanceof DeferredFuture) {
            $deferred = $this->drainDeferred;
            $this->drainDeferred = null;
            $deferred->complete();
        }
    }

    /**
     * Store or clear the last throwable, unless the request belongs to an abandoned flush generation.
     */
    private function recordThrowable(?Throwable $throwable, int $generation): void
    {
        if ($generation !== $this->generation) {
            return;
        }

        $this->lastThrowable = $throwable;
    }

    /**
     * Get or create the future resolved when all in-flight requests finish.
     *
     * @return Future<null>
     */
    private function nextDrainFuture(): Future
    {
        if (! $this->drainDeferred instanceof DeferredFuture) {
            /** @var DeferredFuture<null> $deferred */
            $deferred = new DeferredFuture();
            $this->drainDeferred = $deferred;
        }

        return $this->drainDeferred->getFuture();
    }

    /**
     * Determine whether any active HTTP driver is still reading a pending request.
     */
    private function hasPendingDriverRequests(): bool
    {
        return array_any(
            $this->drivers,
            fn (HttpDriver $driver, int $clientId): bool => ! isset($this->abandonedDrivers[$clientId])
                && $driver->getPendingRequestCount() > 0,
        );
    }
}
