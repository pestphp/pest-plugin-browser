<?php

declare(strict_types=1);

use Amp\DeferredFuture;
use Amp\Http\Server\SocketHttpServer;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Pest\Browser\Drivers\LaravelHttpServer;
use Pest\Browser\Execution;
use Pest\Browser\ServerManager;
use Pest\Browser\Support\Port;
use Symfony\Component\HttpFoundation\StreamedResponse;

use function Pest\Laravel\withServerVariables;
use function Pest\Laravel\withUnencryptedCookie;

// These assertions pin the bound IP, so make the host explicit rather than
// inheriting whatever an earlier test file configured globally.
beforeEach(function (): void {
    pest()->browser()->withHost(null);
});

it('rewrites the URLs on JS files', function (): void {
    // Use a unique filename so parallel workers sharing `public/` don't race on `app.js`.
    $filename = 'app-'.uniqid('', true).'.js';
    $filepath = public_path($filename);

    @file_put_contents(
        $filepath,
        <<<'JS'
        console.log('Hello http://localhost');
        JS,
    );

    try {
        $page = visit('/'.$filename);

        $page->assertSee('http://127.0.0.1')
            ->assertDontSee('http://localhost');
    } finally {
        @unlink($filepath);
    }
});

it('serves JS files bigger than the stream chunk size', function (): void {
    @file_put_contents(
        $filepath = public_path('large.js'),
        str_repeat('// '.str_repeat('x', 77)."\n", 110)."document.title = 'end of file';",
    );

    expect(filesize($filepath))->toBeGreaterThan(8192);

    Route::get('/large', fn (): string => '<html><head><script src="/large.js"></script></head><body>Hello</body></html>');

    visit('/large')
        ->assertTitle('end of file')
        ->assertNoJavascriptErrors();
});

it('accepts connections with Nagle\'s algorithm off', function (): void {
    visit('/');

    $http = ServerManager::instance()->http();
    $server = new ReflectionProperty($http, 'socket')->getValue($http);

    assert($server instanceof SocketHttpServer);

    expect($server->getServers()[0]->getBindContext()->hasTcpNoDelay())->toBeTrue();
});

it('serves responses without compressing them', function (): void {
    // Text over the 860 bytes from which Amp's compression middleware would compress it.
    $filename = 'plain-'.uniqid('', true).'.js';
    @file_put_contents($filepath = public_path($filename), str_repeat('// '.str_repeat('x', 77)."\n", 110));

    try {
        $page = visit('/');

        $encoding = $page->script("async () => { const response = await fetch('/{$filename}', { cache: 'no-store' }); await response.arrayBuffer(); return response.headers.get('content-encoding'); }");

        expect($encoding)->toBeNull();
    } finally {
        @unlink($filepath);
    }
});

it('serves empty JS files', function (): void {
    @file_put_contents(public_path('empty.js'), '');

    visit('/empty.js')->assertDontSee('Internal Server Error');
});

it('includes cookies set in the test', function (): void {
    Route::get('/cookies', fn (Request $request): array => $request->cookies->all());

    withUnencryptedCookie('test-cookie', value: 'test value');
    visit('/cookies')
        ->assertSee(json_encode(['test-cookie' => 'test value']));
});

it('includes server variables set in the test', function (): void {
    Route::get('/server-variables', fn (Request $request): array => $request->server->all());

    withServerVariables(['test-server-key' => 'test value']);
    visit('/server-variables')
        ->assertSee('"test-server-key":"test value"');
});

it('does not re-send a cookie queued in an earlier request', function (): void {
    // Without flush the second response would re-send the queued cookie.
    Route::get('/queue-cookie', function (): string {
        Cookie::queue('queued-probe', 'first-request', 5);

        return 'queued';
    })->middleware(AddQueuedCookiesToResponse::class);
    Route::get('/no-cookie', fn (): string => 'plain')->middleware(AddQueuedCookiesToResponse::class);

    $queued = [];
    Event::listen(RequestHandled::class, function (RequestHandled $event) use (&$queued): void {
        foreach ($event->response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'queued-probe') {
                $queued[] = $event->request->path();
            }
        }
    });

    visit('/queue-cookie')->assertSee('queued');
    visit('/no-cookie')->assertSee('plain');

    expect($queued)->toBe(['queue-cookie']);
});

it('resolves scoped bindings fresh on every request', function (): void {
    // Without flush the second request would get the first request's instance, like a singleton.
    $resolved = 0;
    app()->scoped('scoped-probe', function () use (&$resolved): ArrayObject {
        $resolved++;

        return new ArrayObject();
    });
    Route::get('/scoped-probe', function (): string {
        $probe = app('scoped-probe');
        $probe[] = 'hit';

        return 'hits: '.count($probe);
    });

    visit('/scoped-probe')->assertSee('hits: 1');
    visit('/scoped-probe')->assertSee('hits: 1');

    expect($resolved)->toBe(2);
});

it('keeps a scoped binding the test registered', function (): void {
    // A mock or instance bound by the test must reach every request, as it does with `$this->get()`.
    app()->scoped('scoped-probe', fn (): ArrayObject => new ArrayObject(['source' => 'container']));
    app()->instance('scoped-probe', new ArrayObject(['source' => 'test']));
    Route::get('/scoped-probe', fn (): string => 'source: '.app('scoped-probe')['source']);

    visit('/scoped-probe')->assertSee('source: test');
    visit('/scoped-probe')->assertSee('source: test');
});

it('resolves scoped bindings fresh behind facades', function (): void {
    // Facades cache what they resolve, so without flush the context of one request would reach the next.
    Route::get('/context/add', function (): string {
        Context::add('probe', 'first request');

        return 'added';
    });
    Route::get('/context/read', fn (): string => 'probe: '.Context::get('probe', 'none'));

    visit('/context/add')->assertSee('added');
    visit('/context/read')->assertSee('probe: none');
});

it('forgets scoped instances when the request throws', function (): void {
    // Without exception handling the kernel throws, and the failed request's instances must go too.
    $this->withoutExceptionHandling();
    app()->scoped('scoped-probe', fn (): ArrayObject => new ArrayObject());
    Route::get('/scoped-probe', function (): never {
        $probe = app('scoped-probe');
        $probe[] = 'hit';

        throw new RuntimeException('The request failed.');
    });

    expect(function (): void {
        visit('/scoped-probe')->assertPathIs('/scoped-probe');
    })->toThrow(RuntimeException::class, 'The request failed.');

    expect(app('scoped-probe'))->toHaveCount(0);
});

it('does not leak server exceptions from an earlier request into subsequent requests', function (): void {
    $this->withoutExceptionHandling();

    Route::get('/failing-route', function (): never {
        throw new RuntimeException('First request failed.');
    });
    Route::get('/successful-route', fn (): string => 'success');

    expect(function (): void {
        visit('/failing-route')->assertPathIs('/failing-route');
    })->toThrow(RuntimeException::class, 'First request failed.');

    visit('/successful-route')->assertSee('success');
});

it('keeps the server exception when a 500 page loads a successful stylesheet', function (): void {
    $this->withoutExceptionHandling();

    Route::get('/failing-with-css', fn () => response('<link rel="stylesheet" href="/site.css">failed', 500)
        ->withException(new RuntimeException('Page failed.')));
    Route::get('/site.css', fn (): Illuminate\Contracts\Routing\ResponseFactory|\Illuminate\Http\Response => response('body { color: red; }', 200, ['Content-Type' => 'text/css']));

    expect(function (): void {
        visit('/failing-with-css')->assertSee('failed');
    })->toThrow(RuntimeException::class, 'Page failed.');
});

it('keeps the server exception when a 500 page loads a successful iframe', function (): void {
    $this->withoutExceptionHandling();

    Route::get('/failing-with-iframe', fn () => response('<iframe src="/frame.html"></iframe>failed', 500)
        ->withException(new RuntimeException('Page failed.')));
    Route::get('/frame.html', fn (): Illuminate\Contracts\Routing\ResponseFactory|\Illuminate\Http\Response => response('<p>frame</p>', 200, ['Content-Type' => 'text/html']));

    expect(function (): void {
        visit('/failing-with-iframe')->assertSee('failed');
    })->toThrow(RuntimeException::class, 'Page failed.');
});

it('forgets scoped instances when a streamed response throws', function (): void {
    // The stream callback runs after the kernel has handled the request, so its instances must go even when it fails.
    app()->scoped('scoped-probe', fn (): ArrayObject => new ArrayObject());
    Route::get('/scoped-stream', fn (): StreamedResponse => response()->stream(function (): void {
        $probe = app('scoped-probe');
        $probe[] = 'hit';

        throw new RuntimeException('The stream failed.');
    }));

    visit('/scoped-stream')->assertSee('500');

    expect(app('scoped-probe'))->toHaveCount(0);
});

it('forgets scoped instances when terminating the request throws', function (): void {
    // Terminate runs after the kernel has handled the request, so its instances must go even when it fails.
    app()->scoped('scoped-probe', fn (): ArrayObject => new ArrayObject());
    app()->terminating(function (): void {
        $probe = app('scoped-probe');
        $probe[] = 'hit';

        throw new RuntimeException('Terminating failed.');
    });
    Route::get('/scoped-probe', fn (): string => 'handled');

    visit('/scoped-probe')->assertSee('500');

    expect(app('scoped-probe'))->toHaveCount(0);
});

it('drains a pending failing request before clearing lastThrowable on flush', function (): void {
    $this->withoutExceptionHandling();

    $handled = 0;
    Route::get('/in-flight-failing-route', function () use (&$handled): never {
        $handled++;

        throw new RuntimeException('In-flight request failed.');
    });

    $server = new LaravelHttpServer('127.0.0.1', Port::find());
    $server->start();
    Execution::instance()->tick();

    $client = null;

    try {
        $client = stream_socket_client("tcp://127.0.0.1:{$server->port}");
        expect($client)->not->toBeFalse();
        assert(is_resource($client));

        fwrite(
            $client,
            "GET /in-flight-failing-route HTTP/1.1\r\nHost: 127.0.0.1:{$server->port}\r\nConnection: close\r\n\r\n",
        );
        stream_set_blocking($client, false);

        $server->flush();

        expect($handled)->toBe(1)
            ->and($server->lastThrowable())->toBeNull();

        // Subsequent loop turns (as in the next test) must not surface a stale exception.
        Execution::instance()->tick();
        Execution::instance()->tick();
        Execution::instance()->tick();

        expect($server->lastThrowable())->toBeNull();
        $server->throwLastThrowableIfNeeded();
    } finally {
        if (is_resource($client)) {
            fclose($client);
        }

        $server->stop();
    }
});

it('waits for a suspended in-flight request to finish before clearing lastThrowable on flush', function (): void {
    $this->withoutExceptionHandling();

    Route::get('/earlier-failing-route', function (): never {
        throw new RuntimeException('Earlier request failed.');
    });

    $server = new LaravelHttpServer('127.0.0.1', Port::find());
    $server->start();
    Execution::instance()->tick();

    $started = false;
    $finished = false;
    $lastThrowableBeforeFinish = null;

    Route::get('/suspended-in-flight-failing-route', function () use ($server, &$started, &$finished, &$lastThrowableBeforeFinish): never {
        $started = true;

        Execution::instance()->tick();
        Execution::instance()->tick();
        Execution::instance()->tick();

        $lastThrowableBeforeFinish = $server->lastThrowable();
        $finished = true;

        throw new RuntimeException('Suspended request failed.');
    });

    $earlierClient = null;
    $inFlightClient = null;

    try {
        $earlierClient = stream_socket_client("tcp://127.0.0.1:{$server->port}");
        expect($earlierClient)->not->toBeFalse();
        assert(is_resource($earlierClient));

        fwrite(
            $earlierClient,
            "GET /earlier-failing-route HTTP/1.1\r\nHost: 127.0.0.1:{$server->port}\r\nConnection: close\r\n\r\n",
        );
        stream_set_blocking($earlierClient, false);

        for ($i = 0; $i < 20 && ! $server->lastThrowable() instanceof Throwable; $i++) {
            Execution::instance()->tick();
        }

        expect($server->lastThrowable())->toBeInstanceOf(RuntimeException::class)
            ->and($server->lastThrowable()?->getMessage())->toBe('Earlier request failed.');

        $inFlightClient = stream_socket_client("tcp://127.0.0.1:{$server->port}");
        expect($inFlightClient)->not->toBeFalse();
        assert(is_resource($inFlightClient));

        fwrite(
            $inFlightClient,
            "GET /suspended-in-flight-failing-route HTTP/1.1\r\nHost: 127.0.0.1:{$server->port}\r\nAccept: application/json\r\nConnection: close\r\n\r\n",
        );
        stream_set_blocking($inFlightClient, false);

        for ($i = 0; $i < 20 && ! $started; $i++) {
            Execution::instance()->tick();
        }

        expect($started)->toBeTrue()
            ->and($finished)->toBeFalse();

        $server->flush();

        expect($finished)->toBeTrue()
            ->and($lastThrowableBeforeFinish)->toBeInstanceOf(RuntimeException::class)
            ->and($lastThrowableBeforeFinish?->getMessage())->toBe('Earlier request failed.')
            ->and($server->lastThrowable())->toBeNull();

        Execution::instance()->tick();
        Execution::instance()->tick();

        expect($server->lastThrowable())->toBeNull();
        $server->throwLastThrowableIfNeeded();
    } finally {
        if (is_resource($earlierClient)) {
            fclose($earlierClient);
        }

        if (is_resource($inFlightClient)) {
            fclose($inFlightClient);
        }

        $server->stop();
    }
});

it('stops waiting at the deadline when a request never finishes and ignores it afterwards', function (): void {
    $this->withoutExceptionHandling();

    $started = false;
    $finished = false;
    $release = new DeferredFuture();

    Route::get('/never-finishing-route', function () use (&$started, &$finished, $release): never {
        $started = true;

        $release->getFuture()->await();
        $finished = true;

        throw new RuntimeException('Late request failed.');
    });

    $server = new LaravelHttpServer('127.0.0.1', Port::find(), 0.3);
    $server->start();
    Execution::instance()->tick();

    $client = null;

    try {
        $client = stream_socket_client("tcp://127.0.0.1:{$server->port}");
        expect($client)->not->toBeFalse();
        assert(is_resource($client));

        fwrite(
            $client,
            "GET /never-finishing-route HTTP/1.1\r\nHost: 127.0.0.1:{$server->port}\r\nConnection: close\r\n\r\n",
        );
        stream_set_blocking($client, false);

        for ($i = 0; $i < 20 && ! $started; $i++) {
            Execution::instance()->tick();
        }

        expect($started)->toBeTrue();

        $startedAt = hrtime(true);
        $server->flush();
        $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;

        expect($finished)->toBeFalse()
            ->and($elapsed)->toBeGreaterThanOrEqual(0.25)
            ->and($elapsed)->toBeLessThan(2.0);

        // The abandoned request is not waited for again by the next flush.
        $startedAt = hrtime(true);
        $server->flush();

        expect((hrtime(true) - $startedAt) / 1_000_000_000)->toBeLessThan(0.25);
    } finally {
        if (! $release->isComplete()) {
            $release->complete();
        }

        if (is_resource($client)) {
            fclose($client);
        }

        $server->stop();
    }
});

it('does not carry an exception from a request that finishes after the deadline into the next test', function (): void {
    $this->withoutExceptionHandling();

    $started = false;
    $finished = false;
    $release = new DeferredFuture();

    Route::get('/late-failing-route', function () use (&$started, &$finished, $release): never {
        $started = true;

        $release->getFuture()->await();
        $finished = true;

        throw new RuntimeException('Late request failed.');
    });

    $server = new LaravelHttpServer('127.0.0.1', Port::find(), 0.2);
    $server->start();
    Execution::instance()->tick();

    $client = null;

    try {
        $client = stream_socket_client("tcp://127.0.0.1:{$server->port}");
        expect($client)->not->toBeFalse();
        assert(is_resource($client));

        fwrite(
            $client,
            "GET /late-failing-route HTTP/1.1\r\nHost: 127.0.0.1:{$server->port}\r\nAccept: application/json\r\nConnection: close\r\n\r\n",
        );
        stream_set_blocking($client, false);

        for ($i = 0; $i < 20 && ! $started; $i++) {
            Execution::instance()->tick();
        }

        expect($started)->toBeTrue();

        // The deadline passes while the request is still running, so it is abandoned.
        $server->flush();

        expect($finished)->toBeFalse()
            ->and($server->lastThrowable())->toBeNull();

        // The next test begins; now the abandoned request finishes and fails.
        $release->complete();

        for ($i = 0; $i < 20 && ! $finished; $i++) {
            Execution::instance()->tick();
        }

        Execution::instance()->tick();
        Execution::instance()->tick();

        expect($finished)->toBeTrue()
            ->and($server->lastThrowable())->toBeNull();

        $server->throwLastThrowableIfNeeded();
    } finally {
        if (! $release->isComplete()) {
            $release->complete();
        }

        if (is_resource($client)) {
            fclose($client);
        }

        $server->stop();
    }
});
