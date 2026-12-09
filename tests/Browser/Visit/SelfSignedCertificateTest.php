<?php

declare(strict_types=1);

use Tests\Support\SelfSignedSite;

it('may visit HTTPS URLs with a self-signed certificate', function (): void {
    SelfSignedSite::run(function (string $url): void {
        visit($url)
            ->assertSee('Self-signed HTTPS fixture page');
    });
});
