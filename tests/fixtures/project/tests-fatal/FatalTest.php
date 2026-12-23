<?php

declare(strict_types=1);

namespace Fixture\TestsFatal;

use PHPUnit\Framework\TestCase;

/** A test that ends the PHP process with a fatal error while it runs (memory exhausted), with no mutant active. */
final class FatalTest extends TestCase
{
    public function testExhaustsTheMemory(): void
    {
        ini_set('memory_limit', '32M');
        $data = str_repeat('x', 64 * 1024 * 1024);

        self::assertNotSame('', $data);
    }
}
