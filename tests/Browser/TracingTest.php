<?php

declare(strict_types=1);

use Pest\Browser\Playwright\Tracing;
use Pest\Browser\Support\Trace;
use PHPUnit\Framework\ExpectationFailedException;

it('saves a trace with the steps and the test source', function (): void {
    Route::get('/', fn (): string => 'Hello World');

    $page = visit('/');

    $tracing = $page->page()->context()->tracing();
    $tracing?->start('tracing-saved');

    expect(fn (): Pest\Browser\Api\Webpage => $page->assertSee('Hello Universe'))
        ->toThrow(ExpectationFailedException::class, 'A trace of the test has been saved to [tests/Browser/Traces/tracing-saved.zip]');

    $paths = Tracing::stopAll(save: true, failed: true);

    expect($paths)->toHaveCount(1)
        ->and($paths[0])->toEndWith('tests/Browser/Traces/tracing-saved.zip')
        ->and($paths[0])->toBeFile()
        ->and(Trace::isFailed($paths[0]))->toBeTrue();

    $zip = new ZipArchive();
    $zip->open($paths[0]);

    $trace = (string) $zip->getFromName('trace.trace');
    $stacks = json_decode((string) $zip->getFromName('trace.stacks'), true);

    expect($trace)->toContain("assertSee('Hello Universe')")
        ->and($trace)->toContain('"type":"frame-snapshot"')
        ->and($trace)->toContain('"type":"screencast-frame"')
        ->and($stacks['files'])->toBe([__FILE__])
        ->and($zip->getFromName('resources/src@'.sha1(__FILE__).'.txt'))->toBe(file_get_contents(__FILE__));

    $zip->close();

    unlink($paths[0]);
});

it('saves a trace for a passing test without marking it as failed', function (): void {
    Route::get('/', fn (): string => 'Hello World');

    $page = visit('/');

    $page->page()->context()->tracing()?->start('tracing-passing');

    $page->assertSee('Hello World');

    $paths = Tracing::stopAll(save: true, failed: false);

    expect($paths)->toHaveCount(1)
        ->and($paths[0])->toEndWith('tests/Browser/Traces/tracing-passing.zip')
        ->and($paths[0])->toBeFile()
        ->and(Trace::isFailed($paths[0]))->toBeFalse();

    unlink($paths[0]);
});

it('discards the trace when it is not needed', function (): void {
    Route::get('/', fn (): string => 'Hello World');

    $page = visit('/');

    $page->page()->context()->tracing()?->start('tracing-discarded');

    $page->assertSee('Hello World');

    expect(Tracing::stopAll(save: false))->toBe([])
        ->and(Tracing::isRecording())->toBeFalse()
        ->and(__DIR__.'/Traces/tracing-discarded.zip')->not->toBeFile();
});

it('retains the final DOM snapshot when a handle is the last traced operation', function (string $method): void {
    Route::get('/', fn (): string => '<button>Hello World</button>');

    $webpage = visit('/');
    $page = $webpage->page();
    $page->context()->tracing()?->start('tracing-final-'.$method);

    match ($method) {
        'evaluateExpressionHandle' => $page->evaluateHandle('() => ({ value: "hello" })'),
        'querySelector' => $page->locator('button')->elementHandle(),
    };

    $paths = Tracing::stopAll(save: true);
    $zip = new ZipArchive;
    $zip->open($paths[0]);
    $trace = (string) $zip->getFromName('trace.trace');
    $zip->close();
    unlink($paths[0]);

    $events = array_map(
        fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        array_filter(explode("\n", $trace)),
    );
    $calls = array_values(array_filter($events, fn (array $event): bool => ($event['type'] ?? null) === 'before' && ($event['method'] ?? null) === $method));

    expect($calls)->toHaveCount(1);

    $snapshots = array_filter($events, fn (array $event): bool => ($event['type'] ?? null) === 'frame-snapshot'
        && ($event['snapshot']['callId'] ?? null) === $calls[0]['callId']
        && ($event['snapshot']['phase'] ?? null) === 'after');

    expect($snapshots)->not->toBeEmpty();

    $webpage->assertNoJavaScriptErrors();
})->with(['evaluateExpressionHandle', 'querySelector']);
