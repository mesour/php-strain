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

    /**
     * As Infection's runner does: a regex of the mutator or a global one, against the removed lines of
     * the mutant's diff, anchored to a whole line after its indentation, delimited by a character the
     * regex does not contain.
     */
    public function testIgnoresSourceCodeByRegexAsInfectionDoes(): void
    {
        $mutations = new InfectionMutations([
            '@default' => false,
            'Plus' => ['ignoreSourceCodeByRegex' => ['return \\$a \\+ 1;', '.*#hash.*']],
            'Minus' => true,
            'global-ignoreSourceCodeByRegex' => ['.*Logger::.*'],
        ]);
        $diff = static fn (string $removed, string $added = 'x'): string => "--- Original\n+++ New\n@@ @@\n-$removed\n+$added\n";

        self::assertTrue($mutations->ignoresSourceCode('Plus', $diff('        return $a + 1;')));
        // the whole line must match, not a part of it
        self::assertFalse($mutations->ignoresSourceCode('Plus', $diff('        return $a + 12;')));
        // a regex containing the first delimiter Infection tries
        self::assertTrue($mutations->ignoresSourceCode('Plus', $diff('$s = "#hash" . ($a + 1);')));
        // only removed lines count
        self::assertFalse($mutations->ignoresSourceCode('Plus', $diff('$a + 2;', 'return $a + 1;')));
        // the global regex applies to every mutator, the mutator's own only to it
        self::assertTrue($mutations->ignoresSourceCode('Minus', $diff('    Logger::log($a - 1);')));
        self::assertTrue($mutations->ignoresSourceCode('Plus', $diff('    Logger::log($a + 1);')));
        self::assertFalse($mutations->ignoresSourceCode('Minus', $diff('        return $a + 1;')));
        self::assertFalse($mutations->ignoresSourceCode('TrueValue', $diff('    Logger::log(true);')));
    }
}
