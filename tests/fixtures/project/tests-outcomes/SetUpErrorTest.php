<?php

declare(strict_types=1);

namespace Fixture\TestsOutcomes;

use PHPUnit\Framework\TestCase;

final class SetUpErrorTest extends TestCase
{
    protected function setUp(): void
    {
        if ($this->name() === 'testWithBrokenSetUp') {
            throw new \RuntimeException('setUp broke');
        }
    }

    public function testWithBrokenSetUp(): void
    {
        self::assertTrue(true);
    }

    public function testAfterBrokenSetUp(): void
    {
        self::assertTrue(true);
    }
}
