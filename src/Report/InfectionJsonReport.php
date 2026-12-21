<?php

declare(strict_types=1);

namespace Strain\Report;

/**
 * The JSON report in the shape of Infection's `logs.json`.
 */
final class InfectionJsonReport
{
    private const LISTS = ['escaped' => 'escaped', 'timeouted' => 'timeout', 'killed' => 'killed', 'errored' => 'error', 'uncovered' => 'uncovered'];

    /**
     * @param list<array<string, mixed>> $mutants manifest['mutants']
     * @param array<int, string> $states mutant id => state
     * @param int $ignored mutants not generated because Infection ignores them by a source-code regex
     * @return array<string, mixed>
     */
    public static function build(array $mutants, array $states, int $ignored = 0): array
    {
        $scores = Scores::from($states);
        $report = ['stats' => [
            'totalMutantsCount' => count($mutants) + $ignored,
            'killedCount' => $scores->killed,
            'notCoveredCount' => $scores->notCovered,
            'escapedCount' => $scores->escaped,
            'errorCount' => $scores->errored,
            'syntaxErrorCount' => 0,
            'skippedCount' => $scores->unsupported + $scores->outOfReach,
            'ignoredCount' => $ignored,
            'timeOutCount' => $scores->timedOut,
            'killedByStaticAnalysisCount' => 0,
            'msi' => $scores->msi,
            'mutationCodeCoverage' => $scores->mutationCodeCoverage,
            'coveredCodeMsi' => $scores->coveredMsi,
        ]];

        foreach (self::LISTS as $key => $state) {
            $report[$key] = [];
        }
        foreach ($mutants as $mutant) {
            $key = array_search($states[$mutant['id']] ?? null, self::LISTS, true);
            if ($key === false) {
                continue;
            }
            $report[$key][] = [
                'mutator' => [
                    'mutatorName' => $mutant['mutator'],
                    'originalFilePath' => $mutant['file'],
                    'originalStartLine' => $mutant['line'],
                ],
                'diff' => $mutant['diff'],
            ];
        }

        return $report;
    }

    /**
     * @param array<string, mixed> $report
     */
    public static function write(string $path, array $report): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create the directory $dir");
        }
        $json = json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (@file_put_contents($path, $json) !== strlen($json)) {
            throw new \RuntimeException("Cannot write the JSON report to $path");
        }
    }
}
