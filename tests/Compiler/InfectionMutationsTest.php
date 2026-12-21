<?php

declare(strict_types=1);

namespace Strain\Tests\Compiler;

use PHPUnit\Framework\TestCase;
use Strain\Compiler\InfectionMutations;

final class InfectionMutationsTest extends TestCase
{
    // Infection only mutates code inside class methods and closures, so the
    // fixtures wrap the code in a class (top-level functions yield no mutations).
    public function testYieldsInfectionMutationsForDefaultProfile(): void
    {
        $code = "<?php\nclass C { private function f(\$a, \$b) {\n    return \$a > \$b && true;\n} }\n";
        $sites = (new InfectionMutations(['@default' => true]))->forFile('/x/F.php', $code);
        $names = array_map(fn ($s) => $s->mutatorName, $sites);
        self::assertContains('GreaterThan', $names);
        self::assertContains('LogicalAnd', $names);
        self::assertContains('TrueValue', $names);
        foreach ($sites as $s) {
            self::assertSame(3, $s->startLine);
            self::assertLessThan($s->endPos, $s->startPos);
        }
    }

    public function testHonoursIgnoreAnnotationAndMutatorSelection(): void
    {
        $code = "<?php\nclass C {\n/** @infection-ignore-all */\nfunction f(\$a) { return \$a > 1; }\nfunction g(\$a) { return \$a > 1; }\n}\n";
        $sites = (new InfectionMutations(['GreaterThan' => true]))->forFile('/x/F.php', $code);
        self::assertCount(1, $sites);
        self::assertSame(5, $sites[0]->startLine);
    }
}
