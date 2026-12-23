<?php

declare(strict_types=1);

namespace Fixture\TestsBuildDeprecationProvider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProviderDeprecationTest extends TestCase
{
    /** @return array<string, array{int}> */
    public static function provider(): array
    {
        trigger_error('deprecated in a data provider', E_USER_DEPRECATED);

        return ['one' => [1]];
    }

    #[DataProvider('provider')]
    public function testWithProvider(int $value): void
    {
        self::assertSame(1, $value);
    }

    public function testWithoutProvider(): void
    {
        self::assertTrue(true);
    }
}
