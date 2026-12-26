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
        M::$reached = false;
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
            // Infection's own Break_ mutant of a break in a switch warns as it is compiled; the variant does not.
            set_error_handler(static fn (int $no, string $message): bool => str_starts_with($message, '"continue" targeting switch'), E_WARNING);
            try {
                $direct = $this->load($this->applyDirectly($code, $sites[$i]));
            } finally {
                restore_error_handler();
            }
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

    /** The mutate variant says that the active mutant ran exactly where the record variant says it was reached. */
    #[DataProvider('fixtures')]
    public function testActiveMutantIsMarkedAsReachedWhereTheRecordingReachesIt(string $code): void
    {
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        $mutate = $this->load($r->mutateCode);
        $record = $this->load($r->recordCode);
        $seen = [];
        foreach (self::INPUTS as $in) {
            M::$id = 0;
            M::$reached = false;
            self::outcome(static fn () => $mutate::f(...$in));
            self::assertFalse(M::$reached, 'no mutant is active');
            M::take();
            self::outcome(static fn () => $record::f(...$in));
            $hits = M::take()['hits'];
            foreach ($r->mutants as $m) {
                if ($m->state !== 'ok') {
                    continue;
                }
                M::$id = $m->id;
                M::$reached = false;
                self::outcome(static fn () => $mutate::f(...$in));
                self::assertSame(in_array($m->id, $hits, true), M::$reached, "{$m->mutator} on line {$m->line}");
                $seen[(int) M::$reached] = true;
            }
        }
        self::assertArrayHasKey(1, $seen);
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

    /**
     * Infection turns a `break` that targets a switch into `continue`, which PHP runs as `break` and warns
     * about each time it compiles the file. The variant runs the mutant as the `break` it is, without the
     * warning, which PHPUnit would otherwise attribute to the test that includes the file.
     */
    public function testContinueTargetingASwitchIsSwitchedAsBreak(): void
    {
        $code = (string) file_get_contents(dirname(__DIR__) . '/fixtures/rewriter/control.php');
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        $inSwitch = array_filter($r->mutants, static fn (MutantRecord $m): bool => $m->mutator === 'Break_' && in_array($m->line, [98, 111], true));
        self::assertCount(2, $inSwitch);
        foreach ($inSwitch as $m) {
            self::assertSame(MutantRecord::OK, $m->state);
            self::assertStringContainsString("\n+", $m->diff);
            self::assertStringContainsString('continue;', $m->diff);
        }
        self::assertSame([], self::compileDiagnostics($r->mutateCode));
    }

    /**
     * Compiling a variant raises no warning or deprecation the original does not raise.
     */
    #[DataProvider('fixtures')]
    public function testVariantsCompileWithoutDiagnosticsOfTheirOwn(string $code): void
    {
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        $original = self::compileDiagnostics($code);
        self::assertSame([], array_values(array_diff(self::compileDiagnostics($r->mutateCode), $original)), 'mutate variant');
        self::assertSame([], array_values(array_diff(self::compileDiagnostics($r->recordCode), $original)), 'record variant');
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
        self::assertMatchesRegularExpression('/\\\\Strain\\\\Runtime\\\\M::\$r\[|\$__strain\[/', $r->recordCode);
    }

    /**
     * A function, method or closure with at least two marks writes them through a local reference bound
     * by its first statement; one with a single mark (the probe of a statement whose mutants all sit in
     * an arrow function), an arrow function and code outside functions write into M::$r directly.
     */
    public function testFunctionsWithTwoMarksWriteThroughALocalReference(): void
    {
        $code = <<<'PHP'
            <?php
            $top = 1;
            $top2 = 2;
            function two($a) { $x = $a; return $x; }
            function one($a) { return fn ($x) => $x + $a; }
            function none() {}
            abstract class F {
                abstract public function body();
                public static function f($a) { return $a > 1; }
                public function g() {
                    $h = fn ($x) => $x + 1;
                    return $h;
                }
                public function __construct(private int $p) { $this->p = $p + 1; }
            }
            PHP;
        // Infection mutates only methods and closures; the functions outside classes get sites of their own.
        $sites = [...$this->sites($code), ...self::sitesAt($code, '$top = 1', '$x = $a', '$x + $a')];
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $sites, 1);

        self::assertSame([
            'file' => 'static', 'two' => 'local', 'one' => 'static', 'fn1' => 'static', 'none' => 'none',
            'body' => 'none', 'f' => 'local', 'g' => 'local', 'fn2' => 'static', '__construct' => 'local',
        ], self::forms($r->recordCode));
        self::assertStringContainsString('{ $__strain =& \\Strain\\Runtime\\M::$r; $__strain[-', $r->recordCode);
        self::assertStringNotContainsString('__strain', $r->mutateCode);
    }

    /**
     * A function whose own code (nested arrow functions included) can see or reach its local variables
     * by name keeps the static form; the same construct in a nested closure or class does not decide
     * the form of the outer function.
     */
    #[DataProvider('constructsThatSeeLocals')]
    public function testConstructThatSeesLocalsKeepsTheStaticForm(string $statement, ?string $expression): void
    {
        // A mutant on `$before = $a` (and on `$y = 1`) gives the function a hit and a probe.
        $forms = static fn (string $code): array => self::forms((new SchemataRewriter())
            ->rewrite('/x/F.php', "<?php\n" . $code, self::sitesAt("<?php\n" . $code, '$before = $a', '$y = 1'), 1)->recordCode);

        self::assertSame(['outer' => 'static'], $forms("function outer(\$a) { \$before = \$a; $statement return \$before; }"));
        self::assertSame(
            ['outer' => 'local', 'closure1' => 'static'],
            $forms("function outer(\$a) { \$before = \$a; \$inner = function () use (\$a) { \$y = 1; $statement }; return \$before; }"),
        );
        self::assertSame(
            ['outer' => 'local', 'm' => 'static'],
            $forms("function outer(\$a) { \$before = \$a; \$o = new class { public function m() { \$y = 1; $statement } }; return \$before; }"),
        );
        if ($expression !== null) {
            self::assertSame(
                ['outer' => 'static', 'fn1' => 'none'],
                $forms("function outer(\$a) { \$before = \$a; \$f = fn () => $expression; return \$before; }"),
            );
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function constructsThatSeeLocals(): iterable
    {
        $expressions = [
            'get_defined_vars' => 'get_defined_vars()',
            'compact' => "compact('a')",
            'fully qualified compact' => "\\compact('a')",
            'upper-case compact' => "COMPACT('a')",
            'extract' => "extract(['a' => 2])",
            'call_user_func of compact' => "call_user_func('compact', 'a')",
            'call_user_func_array of get_defined_vars' => "call_user_func_array('Get_Defined_Vars', [])",
            'call_user_func with a named callback' => "call_user_func(args: 'a', callback: 'compact')",
            'string-literal callee' => "'get_defined_vars'()",
            'fully qualified string-literal callee' => "'\\\\Compact'('a')",
            'string-literal call_user_func' => "'call_user_func'('compact', 'a')",
            'eval' => "eval('return 1;')",
            'include' => "include 'x.php'",
            'include_once' => "include_once 'x.php'",
            'require' => "require 'x.php'",
            'require_once' => "require_once 'x.php'",
            'variable variable' => '$$a',
            'variable with an expression name' => "\${'a'}",
            'the local reference' => '$__strain',
            'the local reference in a string' => '"x $__strain"',
        ];
        foreach ($expressions as $name => $expression) {
            yield $name => [$expression . ';', $expression];
        }
        yield 'global declaration of the local reference' => ['global $__strain;', null];
        yield 'static declaration of the local reference' => ['static $__strain;', null];
        yield 'loop variable named like the local reference' => ['foreach ([1] as $__strain) {}', null];
    }

    /**
     * A call through an aliased import is the function the import names: one that sees local variables keeps
     * the static form, also through an aliased call_user_func; and the record variant sees what the original does.
     */
    #[DataProvider('aliasedCallsThatSeeLocals')]
    public function testAliasedImportOfAFunctionThatSeesLocalsKeepsTheStaticForm(string $import, string $call): void
    {
        $code = "<?php\nnamespace Aliased;\n$import\nfunction outer(\$a) { \$before = \$a + 1; \$name = '__strain'; return $call; }\n";
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, self::sitesAt($code, '$a + 1'), 1);

        self::assertSame(['outer' => 'static'], self::forms($r->recordCode));
    }

    /** @return iterable<string, array{string, string}> */
    public static function aliasedCallsThatSeeLocals(): iterable
    {
        yield 'get_defined_vars' => ['use function get_defined_vars as gdv;', 'gdv()'];
        yield 'compact' => ['use function compact as c;', 'c($name)'];
        yield 'extract' => ['use function extract as x;', "x(['before' => 2])"];
        yield 'call_user_func' => ['use function call_user_func as cuf;', "cuf('get_defined_vars')"];
        yield 'call_user_func_array' => ['use function call_user_func_array as cufa;', "cufa('compact', [\$name])"];
    }

    /** A parameter or a captured variable named like the local reference keeps the static form. */
    public function testParameterOrUseNamedLikeTheLocalReferenceKeepsTheStaticForm(): void
    {
        $forms = static fn (string $code): array => self::forms((new SchemataRewriter())
            ->rewrite('/x/F.php', "<?php\n" . $code, self::sitesAt("<?php\n" . $code, '$a = 1', '$b = $a', '$x = 1', '$b = func_get_args()'), 1)->recordCode);

        self::assertSame(['outer' => 'static'], $forms('function outer($__strain) { $a = 1; return $a; }'));
        // The closure captures the outer function's variable of that name, so both keep the static form.
        self::assertSame(
            ['outer' => 'static', 'closure1' => 'static'],
            $forms('function outer($a) { $b = $a; $f = function () use (&$__strain) { $x = 1; return $x; }; return $f; }'),
        );
        // Constructs that do not see local variables leave the local form alone.
        self::assertSame(['outer' => 'local'], $forms('function outer($a) { $b = func_get_args(); return $b; }'));
    }

    /** get_defined_vars() and compact() give the same in the record variant as in the original. */
    public function testFunctionsReadingTheirVariablesSeeTheSameInTheRecordVariant(): void
    {
        $code = (string) file_get_contents(dirname(__DIR__) . '/fixtures/rewriter/locals.php');
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);

        self::assertSame([
            '__construct' => 'local', 'f' => 'local', 'closure1' => 'local', 'closure2' => 'static',
            'fn1' => 'static', 'scaled' => 'local', 'bump' => 'local', 'steps' => 'local', 'own' => 'static',
        ], self::forms($r->recordCode));
        $original = $this->load($code);
        $record = $this->load($r->recordCode);
        foreach (self::INPUTS as $in) {
            self::assertSame(self::outcome(static fn () => $original::f(...$in)), self::outcome(static fn () => $record::f(...$in)));
        }
    }

    /** A generator keeps writing into what M::take() reads after the array was emptied between its steps. */
    public function testGeneratorResumedAfterTakeWritesIntoTheNextTake(): void
    {
        $code = "<?php\nclass F {\n    public static function gen(\$a) {\n        \$x = \$a + 1;\n        yield \$x;\n        \$y = \$x * 2;\n        yield \$y;\n    }\n}\n";
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        self::assertSame(['gen' => 'local'], self::forms($r->recordCode));
        $after = self::idsOf($r, 'Multiplication');
        $record = $this->load($r->recordCode);
        M::take();

        $gen = $record::gen(3);
        self::assertSame(4, $gen->current());
        $first = M::take();
        $gen->next();
        self::assertSame(8, $gen->current());
        $second = M::take();

        self::assertSame([], array_intersect($after, $first['hits']));
        self::assertSame($after, array_values(array_intersect($after, $second['hits'])));
        // the statement before each yield; the yields have no mutant, so no probe
        self::assertCount(1, $first['probes']);
        self::assertCount(1, $second['probes']);
    }

    /** Frames of a recursion still on the stack when M::take() runs write into the next take. */
    public function testRecursionInterruptedByTakeWritesIntoTheNextTake(): void
    {
        $code = "<?php\nclass F {\n    public static function rec(\$n, \$cb) {\n        if (\$n > 0) {\n            self::rec(\$n - 1, \$cb);\n        }\n        \$cb(\$n);\n        return \$n * 2;\n    }\n}\n";
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        self::assertSame(['rec' => 'local'], self::forms($r->recordCode));
        $after = self::idsOf($r, 'Multiplication');
        $record = $this->load($r->recordCode);
        M::take();

        $middle = null;
        self::assertSame(4, $record::rec(2, static function (int $n) use (&$middle): void {
            if ($n === 0) {
                $middle = M::take();
            }
        }));
        $last = M::take();

        self::assertSame([], array_intersect($after, $middle['hits']));
        self::assertSame($after, array_values(array_intersect($after, $last['hits'])));
        // the call of the callback and the return, reached again by the two outer frames
        self::assertCount(2, $last['probes']);
    }

    /** @return list<int> ids of the switched mutants of the mutator */
    private static function idsOf(\Strain\Compiler\RewriteResult $r, string $mutator): array
    {
        $ids = [];
        foreach ($r->mutants as $m) {
            if ($m->mutator === $mutator && $m->state === MutantRecord::OK) {
                $ids[] = $m->id;
            }
        }
        self::assertNotSame([], $ids, $mutator);

        return $ids;
    }

    /**
     * The form of the marks of each function of a record variant, by name, closures and arrow functions
     * numbered in the order they start ("closure1", "fn1"), and of the code outside functions ("file"):
     * "local" (first statement binds $__strain, every own mark writes through it, at least two),
     * "static" (every own mark writes into M::$r), "none" (no marks), or what is wrong.
     *
     * @return array<string, string>
     */
    private static function forms(string $recordCode): array
    {
        $stmts = (new ParserFactory())->createForHostVersion()->parse($recordCode) ?? [];
        $forms = [];
        $file = self::form(null, $stmts);
        if ($file !== 'none') {
            $forms['file'] = $file;
        }
        $closures = $arrows = 0;
        foreach ((new \PhpParser\NodeFinder())->findInstanceOf($stmts, Node\FunctionLike::class) as $function) {
            $name = match (true) {
                $function instanceof Node\Expr\Closure => 'closure' . ++$closures,
                $function instanceof Node\Expr\ArrowFunction => 'fn' . ++$arrows,
                default => $function->name->toString(),
            };
            $forms[$name] = self::form($function, $function instanceof Node\Expr\ArrowFunction ? [$function->expr] : $function->getStmts() ?? []);
        }

        return $forms;
    }

    /**
     * @param list<Node> $body
     */
    private static function form(?Node\FunctionLike $function, array $body): string
    {
        $first = $body[0] ?? null;
        $prologue = $function !== null && $first instanceof Node\Stmt\Expression && $first->expr instanceof Node\Expr\AssignRef
            && $first->expr->var instanceof Node\Expr\Variable && $first->expr->var->name === '__strain'
            && $first->expr->expr instanceof Node\Expr\StaticPropertyFetch && $first->expr->expr->class->toString() === 'Strain\\Runtime\\M'
            && $first->expr->expr->name->toString() === 'r';
        $local = $static = 0;
        $own = static function (array $nodes) use (&$own, &$local, &$static): void {
            foreach ($nodes as $node) {
                if (is_array($node)) {
                    $own($node);
                    continue;
                }
                if (!$node instanceof Node || $node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike) {
                    continue;
                }
                if ($node instanceof Node\Expr\ArrayDimFetch) {
                    if ($node->var instanceof Node\Expr\Variable && $node->var->name === '__strain') {
                        $local++;
                    } elseif ($node->var instanceof Node\Expr\StaticPropertyFetch && $node->var->name->toString() === 'r') {
                        $static++;
                    }
                }
                $own(array_map(static fn (string $name): mixed => $node->$name, $node->getSubNodeNames()));
            }
        };
        $own($body);

        return match (true) {
            $prologue && $static === 0 && $local >= 2 => 'local',
            !$prologue && $local === 0 && $static > 0 => 'static',
            !$prologue && $local === 0 && $static === 0 => 'none',
            default => sprintf('prologue %s, %d local, %d static', $prologue ? 'yes' : 'no', $local, $static),
        };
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

    /**
     * The record variant marks only the statements some mutant refers to as its probe, whatever its
     * state; every statement keeps its number, so the mutants' probes are the ones every statement
     * marked before. A function's form counts the marks it is left with.
     */
    public function testRecordVariantMarksOnlyTheProbesOfMutants(): void
    {
        $code = <<<'PHP'
            <?php
            class F {
                public static function f($a) {
                    $s = [];
                    $t = $a + 1;
                    echo '';
                    $e = \end(array_filter($a));
                    foreach ($s as $x) {
                        $u = $x;
                    }
                    return $t;
                }

                public static function g($a) {
                    $u = $a;
                    return $u;
                }

                public static function h($a): void {
                    $e = \end(array_filter($a));
                    echo '';
                }
            }
            PHP;
        $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
        $offset = static fn (int $n): int => $n === 0 ? 0 : $n - SchemataRewriter::SLOT_SIZE;

        // id => [mutator, probe, state], the probes as every statement was numbered and marked before
        $mutants = [];
        foreach ($r->mutants as $m) {
            $mutants[$offset($m->id)] = [$m->mutator, $offset($m->probe), $m->state];
        }
        self::assertSame([
            1 => ['DecrementInteger', 2, 'ok'], 2 => ['IncrementInteger', 2, 'ok'], 3 => ['Plus', 2, 'ok'],
            4 => ['UnwrapArrayFilter', 4, 'unsupported'], 5 => ['Foreach_', 5, 'ok'], 6 => ['ReturnRemoval', 6, 'ok'],
            7 => ['PublicVisibility', 0, 'unsupported'], 8 => ['ReturnRemoval', 9, 'ok'],
            9 => ['PublicVisibility', 0, 'unsupported'], 10 => ['UnwrapArrayFilter', 10, 'unsupported'],
            11 => ['PublicVisibility', 0, 'unsupported'],
        ], $mutants);
        self::assertSame([2, 4, 5, 6, 9, 10], array_map($offset, self::probesIn($r->recordCode)));
        // h is left with the probe of its first statement, so it writes into M::$r directly.
        self::assertSame(['f' => 'local', 'g' => 'local', 'h' => 'static'], self::forms($r->recordCode));

        $record = $this->load($r->recordCode);
        M::take();
        $record::g(3);
        self::assertSame(['hits' => [8 + SchemataRewriter::SLOT_SIZE], 'probes' => [9 + SchemataRewriter::SLOT_SIZE]], M::take());

        // Infection does not mutate functions outside classes: a file without mutants has no probe.
        $none = "<?php\nfunction z(\$a) { \$b = \$a + 1; return \$b; }\n\$c = z(1);\n";
        self::assertSame([], $this->sites($none));
        self::assertSame([], self::probesIn((new SchemataRewriter())->rewrite('/x/F.php', $none, [], 1)->recordCode));
    }

    /**
     * A site on the expression each snippet is at its first occurrence in the code (those not in the
     * code are skipped), with a mutated node equal to the original, for code Infection does not mutate.
     *
     * @return list<MutationSite>
     */
    private static function sitesAt(string $code, string ...$snippets): array
    {
        $stmts = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];
        $sites = [];
        foreach ($snippets as $snippet) {
            $start = strpos($code, $snippet);
            if ($start === false) {
                continue;
            }
            $end = $start + strlen($snippet) - 1;
            $node = (new \PhpParser\NodeFinder())->findFirst($stmts, static fn (Node $n): bool => $n instanceof Node\Expr
                && $n->getStartFilePos() === $start && $n->getEndFilePos() === $end);
            self::assertNotNull($node, $snippet);
            $sites[] = new MutationSite('Same', $node::class, $start, $end, $node->getStartLine(), $node);
        }

        return $sites;
    }

    /** @return list<int> the probes a record variant marks, ascending */
    private static function probesIn(string $recordCode): array
    {
        preg_match_all('/\[-(\d+)\] = true/', $recordCode, $matches);
        $probes = array_map('intval', $matches[1]);
        sort($probes);

        return $probes;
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
        // The method and the closure bind the local reference before their first statement.
        self::assertSame(['f' => 'local', 'closure1' => 'local'], self::forms($r->recordCode));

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

    /**
     * What PHP reports when it compiles the code (`php -l` with every error shown), without file and line.
     *
     * @return list<string>
     */
    private static function compileDiagnostics(string $code): array
    {
        $file = tempnam(sys_get_temp_dir(), 'strain-lint-');
        file_put_contents($file, $code);
        try {
            exec(PHP_BINARY . ' -d error_reporting=-1 -d display_errors=stdout -d log_errors=0 -l ' . escapeshellarg($file) . ' 2>&1', $out, $exit);
        } finally {
            unlink($file);
        }
        self::assertSame(0, $exit, implode("\n", $out));
        $messages = [];
        foreach ($out as $line) {
            if (preg_match('/^(?:PHP )?(\w[\w ]*):\s+(.*) in \S+ on line \d+$/', $line, $m)) {
                $messages[] = $m[1] . ': ' . $m[2];
            }
        }
        sort($messages);

        return $messages;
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
