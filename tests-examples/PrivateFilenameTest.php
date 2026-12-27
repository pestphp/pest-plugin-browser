<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PrivateFilenameTest extends TestCase
{
    private static string $__filename = 'private';

    public function test_filename(): void
    {
        self::assertSame('private', self::$__filename);
    }
}
