<?php

declare(strict_types=1);

namespace Fixture\TestsDeprecationKinds;

use Fixture\DeprecatedInSource;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/library.php';

/** One deprecation of each trigger PHPUnit 13 tells apart: self (first-party code), direct, indirect. */
final class DeprecationKindsTest extends TestCase
{
    public function testSelfDeprecation(): void
    {
        DeprecatedInSource::call();

        self::assertTrue(true);
    }

    public function testDirectDeprecation(): void
    {
        deprecatedLibraryFunction('deprecated library function called by the test');

        self::assertTrue(true);
    }

    public function testIndirectDeprecation(): void
    {
        libraryFunctionUsingADeprecatedOne();

        self::assertTrue(true);
    }
}
