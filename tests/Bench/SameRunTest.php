<?php

declare(strict_types=1);

namespace Strain\Tests\Bench;

use PHPUnit\Framework\TestCase;

/**
 * bench/same-run.php over hand-written run directories (manifest.json, recording.json, results.json):
 * `base` and variants of it that differ in one thing each.
 */
final class SameRunTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures/bench/same-run';

    public function testIdenticalRunsExitWithZero(): void
    {
        [$code, $out] = $this->sameRun(self::FIXTURES . '/base', self::FIXTURES . '/base');

        self::assertSame(0, $code);
        self::assertSame(
            "Tests with different points: 0\n"
            . "Points outside tests in one run only: 0\n"
            . "Plan (not precise), mutants that differ: 0\n"
            . "Plan (precise), mutants that differ: 0\n"
            . "Mutant states that differ: 0\n"
            . "Identical.\n",
            $out,
        );
    }

    public function testADifferentStateIsReportedWithItsId(): void
    {
        [$code, $out] = $this->sameRun(self::FIXTURES . '/base', self::FIXTURES . '/state');

        self::assertSame(1, $code);
        self::assertStringContainsString("Mutant states that differ: 1\n  5 escaped→killed\n", $out);
        self::assertStringContainsString("Plan (not precise), mutants that differ: 0\n", $out);
        self::assertStringEndsWith("Different.\n", $out);
    }

    public function testIgnoredMutantsAreLeftOut(): void
    {
        [$code, $out] = $this->sameRun(self::FIXTURES . '/base', self::FIXTURES . '/state', '--ignore=5,99');

        self::assertSame(0, $code);
        self::assertStringStartsWith("Ignored mutants: 5, 99\n", $out);
        self::assertStringContainsString("Mutant states that differ: 0\n", $out);
    }

    /**
     * Another order of tests and of their points, other durations and a missing probe no mutant's
     * plan depends on are not differences.
     */
    public function testOrderTimesAndUnneededProbesDoNotCount(): void
    {
        [$code, $out] = $this->sameRun(self::FIXTURES . '/base', self::FIXTURES . '/reordered');

        self::assertSame(0, $code, $out);
        self::assertStringEndsWith("Identical.\n", $out);
    }

    /** Probes are compared only through the plan: without probe 11 mutant 2 is uncovered, not escaped. */
    public function testANeededProbeShowsUpInThePlan(): void
    {
        [$code, $out] = $this->sameRun(self::FIXTURES . '/base', self::FIXTURES . '/probe');

        self::assertSame(1, $code);
        self::assertStringContainsString("Tests with different points: 0\n", $out);
        self::assertStringContainsString("Plan (not precise), mutants that differ: 1\n  2 escaped→uncovered\n", $out);
        self::assertStringContainsString("Plan (precise), mutants that differ: 0\n", $out);
    }

    public function testAMissingFileExitsWithTwo(): void
    {
        [$code, , $err] = $this->sameRun(self::FIXTURES . '/base', self::FIXTURES . '/missing');

        self::assertSame(2, $code);
        self::assertStringContainsString('missing/results.json', $err);
    }

    /** @return array{int, string, string} */
    private function sameRun(string ...$args): array
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bench/same-run.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
