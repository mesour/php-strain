<?php

declare(strict_types=1);

namespace Strain\Report;

/**
 * Mutation scores computed the way Infection does. `unsupported` and `out-of-reach` mutants are not counted in `total`.
 */
final class Scores
{
    private function __construct(
        public readonly int $total,
        public readonly int $killed,
        public readonly int $escaped,
        public readonly int $timedOut,
        public readonly int $errored,
        public readonly int $notCovered,
        public readonly int $unsupported,
        public readonly int $outOfReach,
        public readonly float $msi,
        public readonly float $coveredMsi,
        public readonly float $mutationCodeCoverage,
    ) {
    }

    /**
     * @param array<int, string> $states mutant id => state
     */
    public static function from(array $states): self
    {
        $counts = array_count_values($states);
        $killed = $counts['killed'] ?? 0;
        $escaped = $counts['escaped'] ?? 0;
        $timedOut = $counts['timeout'] ?? 0;
        $errored = $counts['error'] ?? 0;
        $notCovered = $counts['uncovered'] ?? 0;
        $total = $killed + $escaped + $timedOut + $errored + $notCovered;
        $covered = $total - $notCovered;

        return new self(
            $total, $killed, $escaped, $timedOut, $errored, $notCovered,
            $counts['unsupported'] ?? 0, $counts['out-of-reach'] ?? 0,
            self::percent($killed + $timedOut + $errored, $total),
            self::percent($killed + $timedOut + $errored, $covered),
            self::percent($covered, $total),
        );
    }

    private static function percent(int $part, int $whole): float
    {
        return $whole === 0 ? 0.0 : round(100 * $part / $whole, 2);
    }
}
