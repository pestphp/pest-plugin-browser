<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Pest\Browser\Playwright\Playwright;

/*
 * Amp's clock only moves while its loop runs, and a render blocks it. With Amp's default stream
 * timeout of 15 seconds, a render that slow had its own response closed while it was being written.
 */
it('serves the whole page after a render that took longer than 15 seconds', function (): void {
    Route::get('/', function (): string {
        sleep(16);

        return '<html><body>'
            .'<!--'.str_repeat('x', 20_000_000).'-->'
            .'<script>window.pageEnded = true;</script>'
            .'</body></html>';
    });

    Playwright::usingTimeout(30_000, function (): void {
        visit('/')->assertScript('window.pageEnded', true);
    });
});
