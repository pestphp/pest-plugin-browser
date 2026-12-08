<?php

declare(strict_types=1);

use Pest\Browser\Contracts\PlaywrightServer;
use Pest\Browser\ServerManager;

// Exercise the CLI subscribers without requiring a real Playwright installation.
new ReflectionProperty(ServerManager::class, 'playwright')->setValue(ServerManager::instance(), new class implements PlaywrightServer
{
    public function start(): void
    {
        throw new RuntimeException('Playwright startup was attempted.');
    }

    public function stop(): void
    {
        //
    }

    public function url(): string
    {
        throw new LogicException('This fixture does not run a browser.');
    }
});

test('cli plain test', function (): void {
    expect(true)->toBeTrue();
});

test('cli browser test', function (): void {
    visit('/')->assertSee('Example');
})->group('cli-browser');
