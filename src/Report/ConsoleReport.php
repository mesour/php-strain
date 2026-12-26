<?php

declare(strict_types=1);

namespace Strain\Report;

/**
 * The summary printed to the console.
 */
final class ConsoleReport
{
    /**
     * @param list<array<string, mixed>> $mutants manifest['mutants']
     * @param array<int, string> $states mutant id => state of the mode that was run
     * @param Scores|null $precise scores of the precise counting, shown next to the comparison ones (default mode only)
     * @param int $ignored mutants not generated because Infection ignores them by a source-code regex
     * @param array<string, string> $skippedFiles source files the compiler could not compile => why
     * @param int $decidedInFallback mutants whose state a fallback run gave
     * @param int $decidedCold mutants whose state a process without the warm-up gave
     */
    public static function render(array $mutants, array $states, Scores $scores, ?Scores $precise, bool $showMutations, int $ignored = 0, array $skippedFiles = [], int $decidedInFallback = 0, int $decidedCold = 0): string
    {
        $out = '';
        if ($showMutations) {
            foreach ($mutants as $mutant) {
                if (($states[$mutant['id']] ?? null) === 'escaped') {
                    $out .= sprintf("\nEscaped mutant: %s:%d [%s]\n%s\n", $mutant['file'], $mutant['line'], $mutant['mutator'], rtrim($mutant['diff']));
                }
            }
        }

        $reasons = [];
        foreach ($mutants as $mutant) {
            if (($states[$mutant['id']] ?? null) === 'unsupported') {
                $reasons[$mutant['reason'] ?? 'unknown reason'] = ($reasons[$mutant['reason'] ?? 'unknown reason'] ?? 0) + 1;
            }
        }
        ksort($reasons);

        $out .= "\n";
        $out .= sprintf("%d mutants counted\n", $scores->total);
        $out .= sprintf("  %d killed, %d escaped, %d timed out, %d errors, %d not covered\n", $scores->killed, $scores->escaped, $scores->timedOut, $scores->errored, $scores->notCovered);
        $out .= sprintf("  %d unsupported", $scores->unsupported) . ($reasons === [] ? '' : ':') . "\n";
        foreach ($reasons as $reason => $count) {
            $out .= sprintf("    %d x %s\n", $count, $reason);
        }
        $out .= sprintf("  %d out-of-reach\n", $scores->outOfReach);
        if ($ignored > 0) {
            $out .= sprintf("%d ignored by ignoreSourceCodeByRegex (not generated)\n", $ignored);
        }
        if ($skippedFiles !== []) {
            $out .= sprintf("%d file(s) skipped by the compiler, their mutants are not counted:\n", count($skippedFiles));
            foreach ($skippedFiles as $file => $reason) {
                $out .= sprintf("  %s: %s\n", $file, $reason);
            }
        }
        if ($decidedInFallback > 0) {
            $out .= sprintf("Decided in the fallback run: %d mutants\n", $decidedInFallback);
        }
        if ($decidedCold > 0) {
            $out .= sprintf("Decided without the warm-up: %d mutants\n", $decidedCold);
        }

        $out .= "\n";
        $out .= self::line('Mutation Score Indicator (MSI)', $scores->msi, $precise?->msi);
        $out .= self::line('Mutation Code Coverage', $scores->mutationCodeCoverage, $precise?->mutationCodeCoverage);
        $out .= self::line('Covered Code MSI', $scores->coveredMsi, $precise?->coveredMsi);
        if ($precise !== null) {
            $out .= "(precise counting in parentheses)\n";
        }

        return $out;
    }

    private static function line(string $label, float $value, ?float $precise): string
    {
        return sprintf("%-32s %6.2f%%%s\n", $label . ':', $value, $precise === null ? '' : sprintf(' (precise %.2f%%)', $precise));
    }
}
