<?php

declare(strict_types=1);

namespace Fixture\TestsEndsProcess;

use PHPUnit\Framework\TestCase;

/** A test that ends the PHP process while it runs (exit()), with no mutant active. */
final class EndsProcessTest extends TestCase
{
    public function testEndsTheProcess(): void
    {
        exit(0);
    }
}
