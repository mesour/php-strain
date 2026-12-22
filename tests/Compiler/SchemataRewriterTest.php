<?php

declare(strict_types=1);

namespace Strain\Tests\Compiler;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strain\Compiler\InfectionMutations;
use Strain\Compiler\MutantRecord;
use Strain\Compiler\MutationSite;
use Strain\Compiler\SchemataRewriter;
use Strain\Runtime\M;

// Infection only mutates class methods and closures, so every fixture is a
// class "F" with a static method f(); each evaluated variant gets a unique name.
final class SchemataRewriterTest extends TestCase
{
    private const BOOLEAN = "<?php\nclass F { public static function f(\$a, \$b, \$c) { return (\$a > 1 && \$b > 2) || \$c === 3; } }\n";

    private const LOOP = "<?php\nclass F {\n    public static function f(\$a, \$b, \$c) {\n        \$s = 0;\n        foreach (range(1, \$a) as \$i) {\n            if (\$i === \$b) {\n                continue;\n            }\n            \$s += \$i * 2;\n        }\n        return \$s - \$c;\n    }\n}\n";

    /**
     * Arguments of by-reference parameters: a call result may be passed by reference (with a notice),
     * a switch around it may not, so wrapping one would throw on the unmutated path.
     */
    private const BY_REF = <<<'PHP'
        <?php
        class F {
            private static function take(array &$list): int { return count($list); }
            public function grow(array &$list): void { $list[] = 1; }
            public static function f($a, $b, $c) {
                $list = range(0, $a);
                $last = @end(array_filter($list));
                $pop = @array_pop(explode(',', "$a,$b"));
                $taken = @self::take(array_map(fn ($x) => $x + $c, $list));
                $grown = array_values($list);
                (new self())->grow($grown);
                $sorted = [$b, $a, $c];
                sort($sorted);
                return [$last, $pop, $taken, $grown, $sorted, strlen(trim(" $a "))];
            }
        }
        PHP;

    private const INPUTS = [[5, 5, 0], [0, 5, 0], [5, 0, 0], [0, 0, 3], [5, 5, 3], [2, 3, 4], [-2, 1, 2]];

    /**
     * Mutators of the @default profile the rewriter never switches, each with its reason; every other
     * mutator of the profile must give at least one switched mutant on the fixtures.
     */
    private const NEVER_SWITCHED = [
        'PublicVisibility' => 'visibility is not switched yet',
        'ProtectedVisibility' => 'visibility is not switched yet',
        'Finally_' => 'removes a finally block, which is not a statement of a block',
        'Catch_' => 'changes a catch clause, which is not a statement of a block',
        'ElseIfNegation' => 'changes an elseif clause, which is not a statement of a block',
        'ArrayItem' => 'changes an array item, which is not an expression',
        'SpreadOneItem' => 'changes an array item, which is not an expression',
        'SpreadRemoval' => 'changes an array item, which is not an expression',
    ];

    private static int $classCounter = 0;

    protected function tearDown(): void
    {
        M::$id = 0;
        M::take();
    }

    public function testEachSwitchableMutantIdAppearsExactlyOnceInMutateVariant(): void
    {
        $code = self::BOOLEAN;
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 7);
        self::assertNotEmpty($r->mutants);
        $ok = 0;
        foreach ($r->mutants as $m) {
            self::assertSame(7, intdiv($m->id, 65536));
            if ($m->state !== 'ok') {
                continue;
            }
            $ok++;
            self::assertSame(1, preg_match_all('/(?<![0-9])' . $m->id . '(?![0-9])/', $r->mutateCode));
        }
        self::assertGreaterThan(5, $ok);
    }

    #[DataProvider('fixtures')]
    public function testVariantsAreValidPhpAndBehaveLikeOriginalWhenSwitchIsOff(string $code): void
    {
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        $original = $this->load($code);
        $mutate = $this->load($r->mutateCode);
        $record = $this->load($r->recordCode);
        M::$id = 0;
        foreach (self::INPUTS as $in) {
            $expected = self::outcome(static fn () => $original::f(...$in));
            self::assertSame($expected, self::outcome(static fn () => $mutate::f(...$in)));
            self::assertSame($expected, self::outcome(static fn () => $record::f(...$in)));
        }
    }

    #[DataProvider('fixtures')]
    public function testActiveSwitchBehavesLikeTheInfectionMutant(string $code): void
    {
        $sites = $this->sites($code);
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $sites, 1);
        self::assertCount(count($sites), $r->mutants);
        $mutate = $this->load($r->mutateCode);
        $checked = 0;
        foreach ($r->mutants as $i => $m) {
            if ($m->state !== 'ok') {
                continue;
            }
            $direct = $this->load($this->applyDirectly($code, $sites[$i]));
            foreach (self::INPUTS as $in) {
                M::$id = 0;
                $expected = self::outcome(static fn () => $direct::f(...$in));
                M::$id = $m->id;
                self::assertSame($expected, self::outcome(static fn () => $mutate::f(...$in)), "{$m->mutator} on line {$m->line}");
            }
            $checked++;
        }
        self::assertGreaterThan(5, $checked);
    }

    public function testDefaultParameterValueIsUnsupportedAndCodeUntouched(): void
    {
        $code = "<?php\nclass F { public static function f(\$a = true) { return \$a; } }\n";
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        $m = array_values(array_filter($r->mutants, fn ($m) => $m->mutator === 'TrueValue'))[0];
        self::assertSame('unsupported', $m->state);
        self::assertSame('const-context', $m->reason);
        self::assertStringContainsString('$a = true', $r->mutateCode);
        self::assertStringContainsString('$a = true', $r->recordCode);
    }

    public function testMethodVisibilityIsUnsupportedShape(): void
    {
        $code = self::BOOLEAN;
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        $m = array_values(array_filter($r->mutants, fn ($m) => $m->mutator === 'PublicVisibility'))[0];
        self::assertSame('unsupported', $m->state);
        self::assertSame('shape', $m->reason);
        self::assertStringContainsString('public static function f(', $r->mutateCode);
    }

    public function testBreakLevelIsUnsupportedConstContext(): void
    {
        $code = "<?php\nclass F { public static function f() { foreach ([1] as \$x) { foreach ([1] as \$y) { break 2; } } } }\n";
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        $levels = array_filter($r->mutants, fn ($m) => str_contains($m->diff, "\n+") && str_contains($m->diff, 'break 3;'));
        self::assertNotEmpty($levels);
        foreach ($levels as $m) {
            self::assertSame('const-context', $m->reason);
        }
        self::assertStringContainsString('break 2;', $r->mutateCode);
        $this->load($r->mutateCode);
        $this->load($r->recordCode);
    }

    public function testRecordVariantReportsPointsAndProbes(): void
    {
        $code = self::BOOLEAN;
        $sites = $this->sites($code);
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $sites, 1);
        $record = $this->load($r->recordCode);

        // $a > 1 is false, so "$b > 2" is skipped by short-circuit evaluation.
        $record::f(0, 5, 0);
        ['hits' => $hits, 'probes' => $probes] = M::take();

        $skippedFrom = strpos($code, '$b > 2');
        $skippedTo = $skippedFrom + strlen('$b > 2') - 1;
        $evaluatedFrom = strpos($code, '$a > 1');
        $evaluatedTo = $evaluatedFrom + strlen('$a > 1') - 1;
        $seenEvaluated = $seenSkipped = 0;
        foreach ($r->mutants as $i => $m) {
            if ($m->state !== 'ok') {
                continue;
            }
            $site = $sites[$i];
            if ($site->startPos >= $skippedFrom && $site->endPos <= $skippedTo) {
                self::assertNotContains($m->id, $hits, $m->mutator);
                $seenSkipped++;
            }
            if ($site->startPos >= $evaluatedFrom && $site->endPos <= $evaluatedTo) {
                self::assertContains($m->id, $hits, $m->mutator);
                self::assertContains($m->probe, $probes, $m->mutator);
                $seenEvaluated++;
            }
        }
        self::assertGreaterThan(0, $seenSkipped);
        self::assertGreaterThan(0, $seenEvaluated);
        self::assertStringNotContainsString('probe(', $r->mutateCode);
        self::assertStringNotContainsString('hit(', $r->mutateCode);
    }

    #[DataProvider('fixtures')]
    public function testRecordVariantWritesIntoTheArrayInsteadOfCallingM(string $code): void
    {
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);

        self::assertStringNotContainsString('M::hit(', $r->recordCode);
        self::assertStringNotContainsString('M::probe(', $r->recordCode);
        self::assertStringContainsString('\\Strain\\Runtime\\M::$r[', $r->recordCode);
    }

    /**
     * The points and probes the record variant reports, per input, as offsets from the slot's first
     * number: the values the form with M::hit() and M::probe() reported, sorted.
     *
     * @param array<string, array{list<int>, list<int>}> $expected input as JSON => [points, probes]
     */
    #[DataProvider('recordedReach')]
    public function testRecordVariantReportsTheSamePointsAndProbesAsBefore(string $code, array $expected): void
    {
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        $record = $this->load($r->recordCode);
        M::take();
        $offset = static fn (array $numbers): array => array_map(static fn (int $n): int => $n - SchemataRewriter::SLOT_SIZE, $numbers);

        foreach (self::INPUTS as $in) {
            $record::f(...$in);
            ['hits' => $hits, 'probes' => $probes] = M::take();
            self::assertSame($expected[json_encode($in)], [$offset($hits), $offset($probes)], json_encode($in));
        }
    }

    /** @return iterable<string, array{string, array<string, array{list<int>, list<int>}>}> */
    public static function recordedReach(): iterable
    {
        $all = range(1, 14);
        $secondSkipped = [1, 2, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14];
        $thirdSkipped = [1, 2, 3, 4, 5, 6, 7, 11, 12, 13, 14];
        yield 'boolean expression' => [self::BOOLEAN, [
            '[5,5,0]' => [$thirdSkipped, [1]],
            '[0,5,0]' => [$secondSkipped, [1]],
            '[5,0,0]' => [$all, [1]],
            '[0,0,3]' => [$secondSkipped, [1]],
            '[5,5,3]' => [$thirdSkipped, [1]],
            '[2,3,4]' => [$thirdSkipped, [1]],
            '[-2,1,2]' => [$secondSkipped, [1]],
        ]];

        $continues = [range(1, 13), range(1, 6)];
        $neverContinues = [[1, 2, 3, 4, 6, 7, 8, 9, 10, 11, 12, 13], range(1, 5)];
        yield 'loop with statements' => [self::LOOP, [
            '[5,5,0]' => $continues,
            '[0,5,0]' => $neverContinues,
            '[5,0,0]' => $neverContinues,
            '[0,0,3]' => $continues,
            '[5,5,3]' => $continues,
            '[2,3,4]' => $neverContinues,
            '[-2,1,2]' => $continues,
        ]];
    }

    public function testStatementMutantIsSwitchedWithIf(): void
    {
        $code = "<?php\nclass F {\n    public int \$calls = 0;\n    public function touch(): void { \$this->calls++; }\n    public static function f(): int { \$o = new self(); \$o->touch(); return \$o->calls; }\n}\n";
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        $removal = array_values(array_filter($r->mutants, fn ($m) => $m->mutator === 'MethodCallRemoval'))[0];
        self::assertSame('ok', $removal->state);
        $mutate = $this->load($r->mutateCode);

        M::$id = 0;
        self::assertSame(1, $mutate::f());
        M::$id = $removal->id;
        self::assertSame(0, $mutate::f());
    }

    public function testRecordCarriesDiffOfTheMutatedLine(): void
    {
        $code = "<?php\nclass F {\n    private function f(\$a) {\n        return \$a > 1;\n    }\n}\n";
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 3);
        $m = array_values(array_filter($r->mutants, fn ($m) => $m->mutator === 'GreaterThan'))[0];
        self::assertSame(4, $m->line);
        self::assertSame('/x/F.php', $m->file);
        self::assertSame(
            "--- Original\n+++ New\n@@ @@\n-        return \$a > 1;\n+        return \$a >= 1;\n",
            $m->diff,
        );
        self::assertSame(
            ['id', 'file', 'line', 'mutator', 'probe', 'state', 'reason', 'diff'],
            array_keys($m->jsonSerialize()),
        );
        self::assertInstanceOf(MutantRecord::class, $m);
    }

    public function testRemovalOfAStatementIsSwitchedWithEmptyBranch(): void
    {
        $code = "<?php\nclass F {\n    public int \$calls = 0;\n    public function touch(): void { \$this->calls++; }\n    public static function f(): int { \$o = new self(); \$o->touch(); return \$o->calls; }\n}\n";
        $target = array_values(array_filter($this->sites($code), fn ($s) => $s->mutatorName === 'MethodCallRemoval'))[0];
        $removal = new MutationSite($target->mutatorName, $target->nodeClass, $target->startPos, $target->endPos, $target->startLine, []);
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, [$removal], 1);
        self::assertSame('ok', $r->mutants[0]->state);
        self::assertMatchesRegularExpression('/\{\s*\}\s*else\s*\{/', $r->mutateCode);
        $mutate = $this->load($r->mutateCode);
        M::$id = 0;
        self::assertSame(1, $mutate::f());
        M::$id = $r->mutants[0]->id;
        self::assertSame(0, $mutate::f());
    }

    public function testRemovalOfANonStatementIsUnsupportedShape(): void
    {
        $code = "<?php\nclass F {\n    public static function f(): int { try { return 1; } catch (\\Throwable \$e) { return 2; } finally { echo ''; } }\n}\n";
        $sites = (new InfectionMutations(['Finally_' => true]))->forFile('/x/F.php', $code);
        self::assertCount(1, $sites);
        self::assertSame([], $sites[0]->mutated);
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $sites, 1);
        self::assertSame('unsupported', $r->mutants[0]->state);
        self::assertSame('shape', $r->mutants[0]->reason);
        $this->load($r->mutateCode);
        $this->load($r->recordCode);
    }

    public function testCoalesceLeftAndEmptyArgumentAreNeverWrapped(): void
    {
        $code = "<?php\nclass F {\n    public static function f(\$b) { \$m = []; return [\$m['k'] ?? 1, empty(\$m['x']), \$m['q']['r'] ?? \$b]; }\n}\n";
        // Infection has no mutator for a fetch, so the sites are made by hand.
        $sites = [];
        foreach (["\$m['k']", "\$m['x']", "\$m['q']['r']"] as $fetch) {
            $start = strpos($code, $fetch);
            $sites[] = new MutationSite('Test', Node\Expr\ArrayDimFetch::class, $start, $start + strlen($fetch) - 1, 3, new Node\Scalar\Int_(7));
        }
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $sites, 1);
        foreach ($r->mutants as $m) {
            self::assertSame('shape', $m->reason);
        }
        foreach ([$r->recordCode, $r->mutateCode] as $variant) {
            $f = $this->load($variant);
            M::$id = 0;
            set_error_handler(static function (int $no, string $msg): never {
                throw new \ErrorException($msg, 0, $no);
            });
            try {
                self::assertSame([1, true, 2], $f::f(2));
            } finally {
                restore_error_handler();
            }
        }
    }

    /**
     * A call result passed to a by-reference parameter stays unwrapped: of an internal function (by
     * reflection), of a function of the file, and of any method, whose parameters are not known.
     */
    public function testCallResultsBoundToByReferenceParametersAreUnsupportedShape(): void
    {
        $code = self::BY_REF . <<<'PHP'
            function local(array &$x, $y) { return $y; }
            class G { public function g($a) { return [local(array_filter($a), array_filter($a)), \end(array_filter($a))]; } }
            PHP;
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);

        $state = [];
        foreach ($r->mutants as $m) {
            preg_match('/^-(?!--)\s*(.*)$/m', $m->diff, $line);
            $state[$m->mutator . ' ' . trim($line[1])][] = $m->reason ?? 'ok';
        }

        self::assertSame(['shape'], $state['UnwrapArrayFilter $last = @end(array_filter($list));']);
        self::assertSame(['shape'], $state['UnwrapArrayMap $taken = @self::take(array_map(fn ($x) => $x + $c, $list));']);
        self::assertSame(['ok'], $state['UnwrapTrim return [$last, $pop, $taken, $grown, $sorted, strlen(trim(" $a "))];']);
        // local() takes its first argument by reference and its second by value; \end() is the internal one.
        self::assertSame(['shape', 'ok', 'shape'], $state['UnwrapArrayFilter class G { public function g($a) { return [local(array_filter($a), array_filter($a)), \end(array_filter($a))]; } }']);
    }

    /**
     * A plain name is judged by the function it resolves to: one imported with `use function`, or a
     * function of the namespace, is not the internal one of that name. Unless it is declared in the file,
     * it is not known; a plain name in a namespace without either stays the internal function.
     */
    public function testImportedAndNamespacedFunctionsAreNotJudgedByTheInternalOne(): void
    {
        $code = <<<'PHP'
            <?php
            namespace A;
            function end(array $x) { return $x; }
            function keep(array $x) { return $x; }
            class F {
                public static function f($a) {
                    $declared = end(array_filter($a));
                    $kept = keep(array_filter($a));
                    $plain = count(array_filter($a));
                    $global = \count(array_filter($a));
                    return [$declared, $kept, $plain, $global];
                }
            }
            namespace B;
            use function Other\count;
            use function A\keep as k;
            class G {
                public function g($a) {
                    $imported = count(array_filter($a));
                    $aliased = k(array_filter($a));
                    $otherNamespace = end(array_filter($a));
                    $global = \count(array_filter($a));
                    $trimmed = trim(implode(',', array_filter($a)));
                    return [$imported, $aliased, $otherNamespace, $global, $trimmed];
                }
            }
            PHP;
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);

        $state = [];
        foreach ($r->mutants as $m) {
            if ($m->mutator === 'UnwrapArrayFilter') {
                preg_match('/^-(?!--)\s*\$(\w+)/m', $m->diff, $line);
                $state[$line[1]][] = $m->reason ?? 'ok';
            }
        }

        ksort($state);
        $expected = [
            // In A: A\end and A\keep of the file take their argument by value; count() is the internal one.
            'declared' => ['ok'], 'kept' => ['ok'], 'plain' => ['ok'],
            // Fully qualified global names are always the internal function.
            'global' => ['ok', 'ok'],
            // In B: an imported function not in the file is unknown; one imported from the file is known.
            'imported' => ['shape'], 'aliased' => ['ok'],
            // B\end is not in the file, and the internal end() takes its argument by reference.
            'otherNamespace' => ['shape'],
            // A plain name in a namespace without an import or a function of the file is the internal one.
            'trimmed' => ['ok'],
        ];
        ksort($expected);
        self::assertSame($expected, $state);
    }

    /**
     * `?->` skips the rest of the chain when its object is null; wrapping a part of the chain in a switch
     * would end the chain at the parentheses and call the next link on null.
     */
    public function testPartOfANullsafeChainIsNeverWrapped(): void
    {
        $code = "<?php\nclass F {\n    public static function f(?object \$o) { return \$o?->p->q(); }\n}\n";
        $sites = array_values(array_filter($this->sites($code), static fn (MutationSite $s): bool => $s->mutatorName === 'NullSafePropertyCall'));
        self::assertCount(1, $sites);

        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $sites, 1);

        self::assertSame('shape', $r->mutants[0]->reason);
        foreach ([$r->recordCode, $r->mutateCode] as $variant) {
            $f = $this->load($variant);
            self::assertNull($f::f(null));
        }
    }

    /**
     * Only the file's path stays the original, so reflection and errors see the variant's lines; tests
     * that read a method's lines from the source file or check an error's line must see the original ones.
     */
    public function testVariantsKeepTheLinesOfStatementsMethodsAndClasses(): void
    {
        // load() evaluates the code, where declare(strict_types=1) cannot stand first.
        $code = <<<'PHP'
            <?php

            /**
             * A class with attributes, docblocks, comments, a heredoc and multi-line code.
             */
            #[\Attribute(\Attribute::TARGET_CLASS), Marker(F::class)]
            final
            class F
            {
                private const SQL = <<<SQL
                    SELECT 1
                    FROM t
                    SQL;

                /** @return list<int> */
                #[Marker]
                public
                static function f(int $a): array
                {
                    // a comment that would swallow the next line if it were joined to it
                    $lines = [__LINE__];
                    $sum = $a
                        + 1
                        - 2;
                    $text = <<<TXT
                        a {$a}
                        b
                        TXT;
                    $lines[] = (static function () use ($a): int {
                        return __LINE__ + ($a > 1 ? 0 : 0);
                    })();
                    if ($sum > 1 && $text !== '') {
                        $lines[] = __LINE__;
                    }
                    $lines[] = strlen(self::SQL) > 0 ? __LINE__ : 0;

                    return $lines;
                }
            }
            PHP;
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        self::assertNotSame([], array_filter($r->mutants, static fn (MutantRecord $m): bool => $m->state === 'ok'));

        $original = $this->load($code);
        foreach ([$r->recordCode, $r->mutateCode] as $variant) {
            $f = $this->load($variant);
            M::$id = 0;
            self::assertSame([21, 30, 33, 35], $f::f(3));
            self::assertSame($original::f(3), $f::f(3));
            self::assertSame([8, 39], [(new \ReflectionClass($f))->getStartLine(), (new \ReflectionClass($f))->getEndLine()]);
            $method = new \ReflectionMethod($f, 'f');
            self::assertSame([18, 38], [$method->getStartLine(), $method->getEndLine()]);
        }
    }

    /**
     * Every mutator of the @default profile fires on the fixtures, and each gives at least one switched
     * mutant unless it is listed in NEVER_SWITCHED.
     */
    public function testEverySupportedDefaultMutatorIsSwitchedOnTheFixtures(): void
    {
        $fired = [];
        $switched = [];
        foreach (self::fixtures() as [$code]) {
            foreach ((new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1)->mutants as $m) {
                $fired[$m->mutator] = true;
                if ($m->state === MutantRecord::OK) {
                    $switched[$m->mutator] = true;
                }
            }
        }

        $default = (new InfectionMutations(['@default' => true]))->mutatorNames();
        sort($default);
        self::assertCount(158, $default);
        self::assertSame([], array_values(array_diff($default, array_keys($fired))), 'mutators that never fired');
        self::assertSame([], array_values(array_diff($default, array_keys($switched), array_keys(self::NEVER_SWITCHED))), 'supported mutators never switched');
        self::assertSame([], array_values(array_intersect(array_keys(self::NEVER_SWITCHED), array_keys($switched))), 'listed as never switched but switched');
    }

    /** @return iterable<string, array{string}> */
    public static function fixtures(): iterable
    {
        yield 'boolean expression' => [self::BOOLEAN];
        yield 'loop with statements' => [self::LOOP];
        yield 'by-reference arguments' => [self::BY_REF];
        foreach (glob(dirname(__DIR__) . '/fixtures/rewriter/*.php') as $file) {
            yield basename($file, '.php') => [(string) file_get_contents($file)];
        }
    }

    /**
     * What a call gives: its value, or the exception it throws, warnings and notices included.
     * Generated class names and closures' lines are left out of messages.
     *
     * @return array{string, mixed, ...}
     */
    private static function outcome(callable $call): array
    {
        set_error_handler(static function (int $no, string $message): never {
            throw new \ErrorException($message, 0, $no);
        });
        try {
            return ['value', $call()];
        } catch (\Throwable $e) {
            // The directly mutated file is pretty-printed onto other lines, which closures' names carry.
            return ['throws', $e::class, preg_replace(['/\bF\d+_[0-9a-f]{8}\b/', '/(\{closure:[^}]*):\d+\}/'], ['F', '$1}'], $e->getMessage())];
        } finally {
            restore_error_handler();
        }
    }

    /** @return list<MutationSite> */
    private function sites(string $code): array
    {
        return (new InfectionMutations(['@default' => true]))->forFile('/x/F.php', $code);
    }

    /** Evaluates a file declaring class F under a fresh name and returns that name. */
    private function load(string $file): string
    {
        $name = 'F' . ++self::$classCounter . '_' . bin2hex(random_bytes(4));
        $renamed = preg_replace('/\bclass F\b/', 'class ' . $name, $file, 1, $count);
        self::assertSame(1, $count);
        eval('?>' . $renamed);

        return $name;
    }

    /** The file with the site's node replaced by the Infection mutant itself. */
    private function applyDirectly(string $code, MutationSite $site): string
    {
        $ast = (new ParserFactory())->createForHostVersion()->parse($code);
        $traverser = new NodeTraverser(new class ($site) extends NodeVisitorAbstract {
            public function __construct(private readonly MutationSite $site)
            {
            }

            public function leaveNode(Node $node): Node|array|null
            {
                if ($node::class === $this->site->nodeClass
                    && $node->getStartFilePos() === $this->site->startPos
                    && $node->getEndFilePos() === $this->site->endPos) {
                    return $this->site->mutated;
                }

                return null;
            }
        });

        return (new Standard())->prettyPrintFile($traverser->traverse($ast));
    }
}
