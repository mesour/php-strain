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

    /**
     * Infection reflects the class around each method. The project's classes are not loaded here, and
     * Infection's fallback for a class it cannot load only handles classes, not enums or traits, and
     * then needs the parent class instead.
     */
    public function testMutatesMethodsOfEnumsTraitsAndClassesThatCannotBeLoaded(): void
    {
        $code = <<<'PHP'
            <?php
            namespace StrainTest\NotLoaded;
            enum Level { case Low; public function above(int $a): bool { return $a > 1; } }
            trait Helper { public function above(int $a): bool { return $a > 2; } }
            final class Child extends MissingBase { public function above(int $a): bool { return $a > 3; } }
            class Factory { public function make(): object { return new class extends MissingAnonymousBase { public function above(int $a): bool { return $a > 4; } }; } }
            PHP;

        $sites = (new InfectionMutations(['GreaterThan' => true]))->forFile('/x/NotLoaded.php', $code);

        self::assertSame([3, 4, 5, 6], array_map(static fn ($s) => $s->startLine, $sites));
    }

    public function testIgnoresByClassNameOfAClassThatCannotBeLoaded(): void
    {
        $code = "<?php\nnamespace StrainTest\\Ignored;\nclass Service {\nfunction f(\$a) { return \$a > 1; }\nfunction g(\$a) { return \$a > 1; }\n}\n";

        $sites = (new InfectionMutations(['GreaterThan' => ['ignore' => ['StrainTest\Ignored\Service::f']]]))->forFile('/x/Service.php', $code);

        self::assertSame([5], array_map(static fn ($s) => $s->startLine, $sites));
    }
}
