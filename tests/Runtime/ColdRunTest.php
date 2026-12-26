<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use Strain\Runtime\ColdRun;

final class ColdRunTest extends TestCase
{
    /**
     * A state counts only when it says something about the mutant (an `error` is a lost verdict) and the same tests pass
     * with no mutant active.
     */
    public function testOnlyAVerdictOfTestsThatPassWithoutTheMutantCounts(): void
    {
        $mutant = static fn (int $id, string $test): array => ['id' => $id, 'timeout' => 1.0, 'classes' => [['class' => 'A', 'tests' => [$test]]]];
        $states = [1 => 'killed', 2 => 'timeout', 3 => 'error', 4 => 'escaped', 5 => 'killed'];
        $run = static function (array $toRun) use ($states): array {
            $result = [];
            foreach ($toRun as $mutant) {
                // Ids from 100 on are the runs with no mutant: the test of mutant 5 fails there too.
                $result[$mutant['id']] = $states[$mutant['id']] ?? ($mutant['classes'][0]['tests'] === ['order dependent'] ? 'killed' : 'escaped');
            }

            return $result;
        };

        $decided = (new ColdRun($run, static fn (array $left): array => [], 100))
            ->decide([$mutant(1, 'a'), $mutant(2, 'a'), $mutant(3, 'a'), $mutant(4, 'a'), $mutant(5, 'order dependent')]);

        self::assertSame([1 => 'killed', 2 => 'timeout'], $decided);
    }
}
