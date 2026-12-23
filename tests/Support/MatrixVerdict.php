<?php

declare(strict_types=1);

namespace Strain\Tests\Support;

/**
 * What bin/test-matrix reports for one major's PHPUnit run. A run passes only when PHPUnit exited 0
 * and its summary counts at least one test: PHPUnit also exits 0 for "No tests executed!".
 */
final class MatrixVerdict
{
    /** @return array{bool, string} whether the run passed, and the line to print after "PHPUnit <major>: " */
    public static function of(int $exitCode, string $output): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $l): bool => $l !== ''));
        if ($lines === []) {
            return [false, "FAILED (no output, exit $exitCode)"];
        }
        $summary = end($lines);
        $tests = preg_match('/^OK \((\d+) tests?, /', $summary, $m) === 1 || preg_match('/^Tests: (\d+),/', $summary, $m) === 1
            ? (int) $m[1]
            : ($summary === 'No tests executed!' ? 0 : null);

        if ($exitCode === 0 && $tests !== null && $tests > 0) {
            return [true, str_starts_with($summary, 'OK (') ? $summary : "OK ($summary)"];
        }
        if ($tests === null) {
            return [false, "FAILED (no test summary, exit $exitCode: $summary)"];
        }

        return [false, $tests === 0 ? "FAILED (no tests executed, exit $exitCode: $summary)" : "FAILED ($summary)"];
    }
}
