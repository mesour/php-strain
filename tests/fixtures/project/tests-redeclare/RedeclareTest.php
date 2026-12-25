<?php

declare(strict_types=1);

namespace Fixture\TestsRedeclare;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** See phpunit.redeclare.xml. */
final class RedeclareTest extends TestCase
{
    private static bool $registered = false;

    public static function setUpBeforeClass(): void
    {
        if (getenv('FIXTURE_REDECLARE_HOOK') === '1') {
            eval('namespace Fixture\TestsRedeclare; final class DeclaredInHook {}');
        }
    }

    /** @return iterable<string, array{int}> */
    public static function classes(): iterable
    {
        $count = (int) (getenv('FIXTURE_REDECLARE_MANY') ?: 1);
        for ($n = 1; $n <= $count; $n++) {
            yield "class $n" => [$n];
        }
    }

    public function testAdd(): void
    {
        self::assertSame(5, (new Calc())->add(2, 3));
    }

    // Declares a class with eval(), as a test of code generation would: run again in the same process, the declaration
    // is a fatal error ("Cannot redeclare class"), which ends the process. Only this test covers max().
    #[DataProvider('classes')]
    public function testDeclaresAClass(int $n): void
    {
        eval("namespace Fixture\\TestsRedeclare; final class Declared$n { public static function max(int \$a, int \$b): int { return (new \\Fixture\\Calc())->max(\$a, \$b); } }");
        $class = __NAMESPACE__ . "\\Declared$n";

        self::assertSame(3, $class::max(3, 1));
        self::assertSame(3, $class::max(1, 3));
    }

    // Runs after the test that ends the process, and fails the second time it runs in a process.
    public function testRegistersOnce(): void
    {
        if (self::$registered) {
            throw new \LogicException('already registered');
        }
        self::$registered = true;

        self::assertSame(1, (new Calc())->add(1, 0));
    }
}
