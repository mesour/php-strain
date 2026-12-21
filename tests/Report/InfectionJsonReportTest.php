<?php

declare(strict_types=1);

namespace Strain\Tests\Report;

use PHPUnit\Framework\TestCase;
use Strain\Report\InfectionJsonReport;

final class InfectionJsonReportTest extends TestCase
{
    public function testShapeFollowsInfection(): void
    {
        $mutant = static fn (int $id, string $state = 'ok'): array => [
            'id' => $id, 'file' => '/p/src/A.php', 'line' => 10 + $id, 'mutator' => 'Plus', 'probe' => 1,
            'state' => $state, 'reason' => null, 'diff' => "--- a\n+++ b\n-x\n+y",
        ];
        $mutants = [$mutant(1), $mutant(2), $mutant(3), $mutant(4), $mutant(5), $mutant(6, 'unsupported'), $mutant(7)];
        $states = [1 => 'killed', 2 => 'escaped', 3 => 'timeout', 4 => 'error', 5 => 'uncovered', 6 => 'unsupported', 7 => 'out-of-reach'];

        $report = InfectionJsonReport::build($mutants, $states);

        self::assertSame([
            'totalMutantsCount', 'killedCount', 'notCoveredCount', 'escapedCount', 'errorCount', 'syntaxErrorCount', 'skippedCount',
            'ignoredCount', 'timeOutCount', 'killedByStaticAnalysisCount', 'msi', 'mutationCodeCoverage', 'coveredCodeMsi',
        ], array_keys($report['stats']));
        self::assertSame(7, $report['stats']['totalMutantsCount']);
        self::assertSame(2, $report['stats']['skippedCount']);
        self::assertSame(1, $report['stats']['timeOutCount']);
        self::assertSame(60.0, $report['stats']['msi']);
        self::assertSame(['stats', 'escaped', 'timeouted', 'killed', 'errored', 'uncovered'], array_keys($report));
        self::assertSame(['mutator', 'diff'], array_keys($report['escaped'][0]));
        self::assertSame(['mutatorName' => 'Plus', 'originalFilePath' => '/p/src/A.php', 'originalStartLine' => 12], $report['escaped'][0]['mutator']);
        self::assertCount(1, $report['timeouted']);
        self::assertCount(1, $report['errored']);
        self::assertCount(1, $report['uncovered']);
    }

    /** Infection counts mutants ignored by a source-code regex in the total and as ignored, not in the scores. */
    public function testIgnoredMutantsAreInTheTotalAndTheirOwnCount(): void
    {
        $mutants = [['id' => 1, 'file' => '/p/A.php', 'line' => 1, 'mutator' => 'Plus', 'probe' => 1, 'state' => 'ok', 'reason' => null, 'diff' => '']];

        $report = InfectionJsonReport::build($mutants, [1 => 'killed'], 3);

        self::assertSame(4, $report['stats']['totalMutantsCount']);
        self::assertSame(3, $report['stats']['ignoredCount']);
        self::assertSame(100.0, $report['stats']['msi']);
    }

    public function testWriteThatFailsThrows(): void
    {
        $dir = sys_get_temp_dir() . '/strain-report-' . bin2hex(random_bytes(4));
        mkdir($dir . '/report.json', 0777, true);
        $thrown = null;
        try {
            InfectionJsonReport::write($dir . '/report.json', ['stats' => []]);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        } finally {
            rmdir($dir . '/report.json');
            rmdir($dir);
        }
        self::assertStringContainsString($dir . '/report.json', $thrown?->getMessage() ?? 'nothing thrown');
    }

    public function testWriteCreatesTheDirectory(): void
    {
        $dir = sys_get_temp_dir() . '/strain-report-' . bin2hex(random_bytes(4));
        InfectionJsonReport::write($dir . '/sub/report.json', ['stats' => []]);

        self::assertSame(['stats' => []], json_decode((string) file_get_contents($dir . '/sub/report.json'), true));
        unlink($dir . '/sub/report.json');
        rmdir($dir . '/sub');
        rmdir($dir);
    }
}
