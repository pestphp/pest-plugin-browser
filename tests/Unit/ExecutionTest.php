<?php

declare(strict_types=1);

use Pest\Browser\Execution;
use Pest\Browser\Playwright\Playwright;
use PHPUnit\Framework\ExpectationFailedException;

beforeEach(function (): void {
    $this->previousTimeout = Playwright::timeout();
});

afterEach(function (): void {
    Playwright::setTimeout($this->previousTimeout);
});

it('pauses between the retries of a failing expectation', function (): void {
    Playwright::setTimeout(500);
    $attempts = 0;

    $failing = function () use (&$attempts): never {
        $attempts++;

        throw new ExpectationFailedException('Not yet.');
    };

    expect(fn (): mixed => Execution::instance()->waitForExpectation($failing))
        ->toThrow(ExpectationFailedException::class, 'Not yet.');

    // Retries after 0, 20 and 50 ms, then every 100 ms, and a last attempt once the timeout is up.
    expect($attempts)->toBeGreaterThanOrEqual(6)->toBeLessThanOrEqual(10);
});

it('retries a failing expectation at once before pausing', function (): void {
    Playwright::setTimeout(1000);
    $attempts = 0;
    $start = hrtime(true);

    $result = Execution::instance()->waitForExpectation(function () use (&$attempts): string {
        if (++$attempts < 3) {
            throw new ExpectationFailedException('Not yet.');
        }

        return 'passed';
    });

    expect($result)->toBe('passed')
        ->and($attempts)->toBe(3)
        ->and((hrtime(true) - $start) / 1_000_000)->toBeLessThan(100);
});
