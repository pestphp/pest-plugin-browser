<?php

declare(strict_types=1);

use Pest\Browser\Configuration;
use Pest\Browser\Playwright\Playwright;

beforeEach(function (): void {
    $this->originalLaunchOptions = Playwright::launchOptions();

    Playwright::setLaunchOptions([]);
});

afterEach(function (): void {
    Playwright::setLaunchOptions($this->originalLaunchOptions);
});

it('defaults to no extra launch options', function (): void {
    expect(Playwright::launchOptions())->toBe([]);
});

it('can set launch options via configuration', function (): void {
    $config = new Configuration();

    $result = $config->launchOptions(['ignoreDefaultArgs' => ['--hide-scrollbars']]);

    expect($result)->toBeInstanceOf(Configuration::class);
    expect(Playwright::launchOptions())->toBe(['ignoreDefaultArgs' => ['--hide-scrollbars']]);
});

it('replaces the launch options set before', function (): void {
    $config = new Configuration();

    $config->launchOptions(['args' => ['--lang=nl']]);
    $config->launchOptions(['ignoreDefaultArgs' => ['--hide-scrollbars']]);

    expect(Playwright::launchOptions())->toBe(['ignoreDefaultArgs' => ['--hide-scrollbars']]);
});
