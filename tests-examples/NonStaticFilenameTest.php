<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class NonStaticFilenameTest extends TestCase
{
    public string $__filename = 'instance';

    public function test_filename(): void
    {
        self::assertSame('instance', $this->__filename);
    }
}
