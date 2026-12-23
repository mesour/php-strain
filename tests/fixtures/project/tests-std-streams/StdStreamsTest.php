<?php

declare(strict_types=1);

namespace Fixture\TestsStdStreams;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

/** See phpunit.std-streams.xml. */
final class StdStreamsTest extends TestCase
{
    public function testAdd(): void
    {
        self::write('add');

        self::assertSame(5, (new Calc())->add(2, 3));
    }

    // Lacks the equal case, so a `>` to `>=` mutant escapes.
    public function testMax(): void
    {
        self::write('max');

        self::assertSame(3, (new Calc())->max(3, 1));
    }

    private static function write(string $test): void
    {
        if (getenv('FIXTURE_QUIET') === '1') {
            return;
        }
        fwrite(STDERR, "fixture: STDERR in test $test\n");
        fwrite(STDOUT, "fixture: STDOUT in test $test\n");
        fflush(STDOUT);
    }
}
