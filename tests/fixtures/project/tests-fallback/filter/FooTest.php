<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackFilter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Test names a --filter regular expression could match more of than meant: data sets named with regular expression
// metacharacters, with the text PHPUnit puts before a data set's name and with "#", a method whose name is a prefix of
// another's, and a method name FooTestCase has too (its class name has this one's as a prefix).
final class FooTest extends TestCase
{
    /** @return iterable<array-key, array{string}> */
    public static function names(): iterable
    {
        yield ['first'];
        yield 'a.b' => ['dot'];
        yield 'a+b' => ['plus'];
        yield '(a)' => ['parentheses'];
        yield 'a|b' => ['bar'];
        yield '.*' => ['any'];
        yield 'a/b' => ['slash'];
        yield 'x$' => ['dollar'];
        yield '#1' => ['hash'];
        yield 'say "hi"' => ['quotes'];
        yield 'with data set "a|b"' => ['nested'];
    }

    #[DataProvider('names')]
    public function testValue(string $value): void
    {
        self::assertNotSame('', $value);
    }

    public function testValueTwice(): void
    {
        self::assertTrue(true);
    }

    public function testSame(): void
    {
        self::assertTrue(true);
    }
}
