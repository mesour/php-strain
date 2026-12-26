<?php

declare(strict_types=1);

namespace Strain\Compiler;

use OverflowException;
use PhpParser\Comment;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Const_;
use PhpParser\Node\Expr;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PhpParser\Token;

/**
 * Embeds every mutant of a file as a runtime switch on \Strain\Runtime\M.
 *
 * Produces two variants of the file: the record variant writes which switches
 * and statements were reached into M::$r (a function with two or more marks through a local
 * reference to it, see leaveFunction()) and never mutates. Every statement is numbered as a
 * probe, but only those some mutant refers to as its probe are marked. The mutate variant runs the
 * mutant whose id is in M::$id. Sites that cannot be switched are left as they
 * are and reported as unsupported.
 *
 * Both variants keep the original line of every statement, of the closing brace of every
 * function and class, and of the keyword that starts a function or class (which reflection
 * reports), because only the file's path stays the original: see keepLines().
 */
final class SchemataRewriter
{
    public const SLOT_SIZE = 65536;

    private const SWITCH_CLASS = 'Strain\Runtime\M';

    private const PROBE = 'strainProbe';

    /** Marker comment carrying the line the code after it must start on; removed by keepLines(). */
    private const LINE_MARKER = '/*strain-line:%d*/';

    /** Nodes whose content must be a constant expression, so no switch can live inside them. */
    private const CONST_CONTEXT = [
        Param::class, Stmt\ClassConst::class, Const_::class, Stmt\Property::class,
        AttributeGroup::class, Stmt\EnumCase::class, Stmt\Static_::class, Stmt\Declare_::class,
    ];

    /** The local variable a function binds to M::$r when it writes its marks through it. */
    private const LOCAL = '__strain';

    /** A function with fewer marks than this writes them into M::$r directly (the binding costs more). */
    private const LOCAL_MIN_MARKS = 2;

    /** Functions that read or write the caller's local variables by name (lower case). */
    private const SEE_LOCALS = ['get_defined_vars', 'compact', 'extract'];

    /** Statements that only declare something: never probed, never switched. */
    private const DECLARATIONS = [
        Stmt\ClassLike::class, Stmt\Function_::class, Stmt\Use_::class, Stmt\GroupUse::class,
        Stmt\Namespace_::class, Stmt\Declare_::class, Stmt\HaltCompiler::class,
    ];

    private readonly Parser $parser;

    private readonly Standard $printer;

    // State of the variant being built.

    private bool $record = false;

    /** @var list<MutationSite> */
    private array $sites = [];

    /** @var list<int> mutant id of each site */
    private array $ids = [];

    /** @var array<string, list<int>> node key => indexes of its sites */
    private array $sitesByNode = [];

    /** @var array<int, string> site index => reason it is unsupported */
    private array $reasons = [];

    /** @var array<int, int> site index => probe of the nearest enclosing statement */
    private array $probes = [];

    /** @var array<int, true> probes some site refers to, the only ones the record variant marks */
    private array $neededProbes = [];

    private int $slot = 0;

    private int $probeCount = 0;

    /** @var list<array{Node, bool}> nodes from the root to the current one, each with "sits in a statement block" */
    private array $path = [];

    /** @var list<Token> tokens of the file being rewritten */
    private array $tokens = [];

    /** @var array<string, Stmt\Function_> functions the file declares, by lower-case fully qualified name */
    private array $functions = [];

    /**
     * Functions around the current node in the record variant, innermost last: whether it may use the
     * local form, and the marks of its own code (written into M::$r until the function is left).
     *
     * @var list<array{bool, list<Expr\ArrayDimFetch>}>
     */
    private array $frames = [];

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForHostVersion();
        $this->printer = new Standard();
    }

    /**
     * @param list<MutationSite> $sites
     */
    public function rewrite(string $absPath, string $code, array $sites, int $slot): RewriteResult
    {
        if (count($sites) >= self::SLOT_SIZE) {
            throw new OverflowException(sprintf('%s has %d mutants, at most %d fit in a slot.', $absPath, count($sites), self::SLOT_SIZE - 1));
        }

        $this->sites = array_values($sites);
        $this->slot = $slot;
        $this->ids = [];
        $this->sitesByNode = [];
        foreach ($this->sites as $i => $site) {
            $this->ids[$i] = $slot * self::SLOT_SIZE + $i + 1;
            $this->sitesByNode[self::key($site->nodeClass, $site->startPos, $site->endPos)][] = $i;
        }

        $recordCode = $this->variant($code, true);
        $probes = $this->probes;
        $mutateCode = $this->variant($code, false);

        $mutants = [];
        foreach ($this->sites as $i => $site) {
            // A site that matched no node is a mismatch between the parses; it stays untouched.
            $reason = array_key_exists($i, $probes) ? $this->reasons[$i] ?? null : 'unmatched';
            $mutants[] = new MutantRecord(
                $this->ids[$i],
                $absPath,
                $site->startLine,
                $site->mutatorName,
                $probes[$i] ?? 0,
                $reason === null ? MutantRecord::OK : MutantRecord::UNSUPPORTED,
                $reason,
                $this->diff($code, $site),
            );
        }

        return new RewriteResult($recordCode, $mutateCode, $mutants);
    }

    private function variant(string $code, bool $record): string
    {
        $this->record = $record;
        $this->reasons = [];
        $this->probes = [];
        $this->neededProbes = [];
        $this->probeCount = 0;
        $this->path = [];
        $this->frames = [];

        $stmts = $this->parser->parse($code) ?? [];
        $this->tokens = $this->parser->getTokens();
        // Only adds what names resolve to (namespace, `use function`) as attributes; the nodes stay as written.
        (new NodeTraverser(new NameResolver(new Collecting(), ['replaceNodes' => false])))->traverse($stmts);
        $this->functions = [];
        foreach ((new NodeFinder())->findInstanceOf($stmts, Stmt\Function_::class) as $function) {
            $name = $function->namespacedName ?? $function->name;
            $this->functions[$name->toLowerString()] ??= $function;
        }
        $this->markLines($stmts);
        $stmts = $this->walkBlock($stmts);

        return self::keepLines($this->printer->prettyPrintFile($stmts));
    }

    /**
     * A list of statements that runs in order: function bodies, blocks and the file itself.
     *
     * @param array<Node> $stmts
     * @return list<Node>
     */
    private function walkBlock(array $stmts): array
    {
        if ($this->record) {
            foreach ($stmts as $stmt) {
                if (!$stmt instanceof Stmt\Nop && !self::isAnyOf($stmt, self::DECLARATIONS)) {
                    $stmt->setAttribute(self::PROBE, $this->newProbe());
                }
            }
        }

        $out = [];
        foreach ($stmts as $stmt) {
            $probe = $stmt->getAttribute(self::PROBE);
            $result = $this->walk($stmt, true);
            // Every site whose nearest statement this is was met while walking it.
            if ($this->record && $probe !== null && isset($this->neededProbes[$probe])) {
                $out[] = new Stmt\Expression($this->probeMark($probe));
            }
            array_push($out, ...(is_array($result) ? $result : [$result]));
        }

        return $out;
    }

    /**
     * @return Node|list<Node> a list only for a switched statement inside a block
     */
    private function walk(Node $node, bool $inBlock): Node|array
    {
        $this->path[] = [$node, $inBlock];
        if ($this->record && $node instanceof Node\FunctionLike) {
            $this->frames[] = [!$node instanceof Expr\ArrowFunction && !self::seesLocals($node), []];
        }

        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->$name;
            if ($child instanceof Node) {
                $node->$name = $this->walk($child, false);
            } elseif (is_array($child)) {
                if ($name === 'stmts') {
                    $this->markLines($child);
                }
                $node->$name = $name === 'stmts' && !$node instanceof Stmt\ClassLike
                    ? $this->walkBlock($child)
                    : $this->walkList($child);
                if ($name === 'stmts' && ($node instanceof Stmt\ClassLike || $node instanceof Node\FunctionLike)) {
                    // The closing brace follows the last statement on the line it had.
                    $node->$name[] = new Stmt\Nop(['comments' => [self::lineMarker($node->getEndLine())]]);
                }
            }
        }

        if ($this->record && $node instanceof Node\FunctionLike) {
            $this->leaveFunction($node);
        }
        $result = $this->switchSites($node);
        array_pop($this->path);

        return $result;
    }

    /**
     * Gives the function just walked the local form when it may use it and has enough marks of its own:
     * `$__strain = &M::$r;` before its first statement, printed right after the body's opening brace (the
     * first statement's line marker still brings that statement to its line), and every own mark through it.
     */
    private function leaveFunction(Node\FunctionLike $function): void
    {
        [$local, $marks] = array_pop($this->frames);
        if (!$local || count($marks) < self::LOCAL_MIN_MARKS || !is_array($function->stmts ?? null)) {
            return;
        }

        foreach ($marks as $mark) {
            $mark->var = new Expr\Variable(self::LOCAL);
        }
        array_unshift($function->stmts, new Stmt\Expression(new Expr\AssignRef(
            new Expr\Variable(self::LOCAL),
            new Expr\StaticPropertyFetch(new FullyQualified(self::SWITCH_CLASS), 'r'),
        )));
    }

    /**
     * Whether the function's own code (its parameters and body with nested arrow functions, which share
     * its variables by name, and the variables nested closures capture; not the bodies of nested closures,
     * functions and classes) could see a local variable bound by the record variant: it reads or writes
     * variables by name (get_defined_vars, compact, extract, also through an aliased import, a string-literal
     * callee or call_user_func with the name as a literal, which PHP compiles as a direct call), runs code in its scope (eval, include, require),
     * uses a variable variable, or a variable of that name.
     */
    private static function seesLocals(Node\FunctionLike $function): bool
    {
        $nodes = [...$function->getParams(), ...($function instanceof Expr\Closure ? $function->uses : []),
            ...($function instanceof Expr\ArrowFunction ? [$function->expr] : $function->getStmts() ?? [])];

        while ($nodes !== []) {
            $node = array_pop($nodes);
            if (is_array($node)) {
                array_push($nodes, ...$node);
                continue;
            }
            if (!$node instanceof Node || $node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_) {
                continue;
            }
            if ($node instanceof Expr\Closure) {
                array_push($nodes, ...$node->uses);
                continue;
            }
            if ($node instanceof Expr\Eval_ || $node instanceof Expr\Include_
                || ($node instanceof Expr\Variable && (!is_string($node->name) || $node->name === self::LOCAL))
                || ($node instanceof Expr\FuncCall && self::callSeesLocals($node))) {
                return true;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $nodes[] = $node->$name;
            }
        }

        return false;
    }

    private static function callSeesLocals(Expr\FuncCall $call): bool
    {
        if ($call->name instanceof Name) {
            // An aliased import (`use function compact as c`) calls the function it names.
            $resolved = $call->name->getAttribute('resolvedName');
            $name = ($resolved instanceof Name ? $resolved : $call->name)->getLast();
        } elseif ($call->name instanceof String_) {
            // `'compact'()`: PHP compiles a literal callee as a direct call.
            $name = ltrim($call->name->value, '\\');
        } else {
            // `$f()` cannot call these: PHP refuses a dynamic call of them.
            return false;
        }
        if (in_array(strtolower($name), self::SEE_LOCALS, true)) {
            return true;
        }
        if (!in_array(strtolower($name), ['call_user_func', 'call_user_func_array'], true)) {
            return false;
        }
        $callback = $call->args[0] ?? null;
        foreach ($call->args as $arg) {
            if ($arg instanceof Arg && $arg->name?->toString() === 'callback') {
                $callback = $arg;
            }
        }

        return $callback instanceof Arg && $callback->value instanceof String_
            && in_array(strtolower(ltrim($callback->value->value, '\\')), self::SEE_LOCALS, true);
    }

    /**
     * @param array<mixed> $items
     * @return array<mixed>
     */
    private function walkList(array $items): array
    {
        foreach ($items as $k => $item) {
            if ($item instanceof Node) {
                $items[$k] = $this->walk($item, false);
            }
        }

        return $items;
    }

    /**
     * @return Node|list<Node>
     */
    private function switchSites(Node $node): Node|array
    {
        $indexes = $this->sitesByNode[self::key($node::class, $node->getStartFilePos(), $node->getEndFilePos())] ?? [];

        /** @var array<int, Node|list<Node>> $mutants id => mutated code */
        $mutants = [];
        foreach ($indexes as $i) {
            $this->probes[$i] = $this->enclosingProbe();
            $this->neededProbes[$this->probes[$i]] = true;
            $reason = $this->unsupportedReason($node, $this->sites[$i]->mutated);
            if ($reason !== null) {
                $this->reasons[$i] = $reason;
            } else {
                $mutants[$this->ids[$i]] = self::onOneLine($this->sites[$i]->mutated);
            }
        }

        if ($mutants === []) {
            return $node;
        }

        return $node instanceof Expr ? $this->switchExpr($node, $mutants) : $this->switchStmt($node, $mutants);
    }

    /**
     * @param array<int, Node|list<Node>> $mutants
     */
    private function switchExpr(Expr $original, array $mutants): Expr
    {
        if ($this->record) {
            return new Expr\Ternary($this->hitMark(array_keys($mutants)), new Expr\ConstFetch(new Name('null')), $original);
        }

        if (count($mutants) === 1) {
            return new Expr\Ternary($this->isActive(array_key_first($mutants)), $mutants[array_key_first($mutants)], $original);
        }

        $arms = [];
        foreach ($mutants as $id => $mutated) {
            // The mark is true, so the arm gives the mutated expression.
            $arms[] = new MatchArm([new Int_($id)], new Expr\Ternary($this->reachedMark(), $mutated, new Expr\ConstFetch(new Name('null'))));
        }
        $arms[] = new MatchArm(null, $original);

        return new Expr\Match_($this->activeId(), $arms);
    }

    /**
     * @param array<int, Node|list<Node>> $mutants
     * @return list<Stmt>
     */
    private function switchStmt(Stmt $original, array $mutants): array
    {
        if ($this->record) {
            return [new Stmt\Expression($this->hitMark(array_keys($mutants))), $original];
        }

        $branches = [];
        foreach ($mutants as $id => $mutated) {
            $mutated = $this->continueTargetingSwitchAsBreak($mutated);
            $branches[] = [$this->isActive($id), is_array($mutated) ? $mutated : [$mutated]];
        }
        [$cond, $stmts] = array_shift($branches);

        return [new Stmt\If_($cond, [
            'stmts' => $stmts,
            'elseifs' => array_map(fn (array $b) => new Stmt\ElseIf_($b[0], $b[1]), $branches),
            'else' => new Stmt\Else_([$original]),
        ])];
    }

    /**
     * A `continue` whose target is a switch (Infection's Break_ mutant of a `break` inside a case) runs as
     * `break`, and PHP warns about it each time it compiles the file; the mutant is given as that `break`.
     * The target is the loop or switch as many levels out as the statement says, counted from the
     * statement being replaced (the last node of the path), up to the function or class it is in.
     *
     * @param Node|list<Node> $mutated
     * @return Node|list<Node>
     */
    private function continueTargetingSwitchAsBreak(Node|array $mutated): Node|array
    {
        if (is_array($mutated)) {
            return array_map(fn (Node $stmt): Node => $this->continueTargetingSwitchAsBreak($stmt), $mutated);
        }
        if (!$mutated instanceof Stmt\Continue_ || ($mutated->num !== null && !$mutated->num instanceof Int_)) {
            return $mutated;
        }

        $levels = $mutated->num === null ? 1 : $mutated->num->value;
        for ($i = count($this->path) - 2; $i >= 0; $i--) {
            $ancestor = $this->path[$i][0];
            if ($ancestor instanceof Node\FunctionLike || $ancestor instanceof Stmt\ClassLike) {
                break;
            }
            if (self::isAnyOf($ancestor, [Stmt\For_::class, Stmt\Foreach_::class, Stmt\While_::class, Stmt\Do_::class, Stmt\Switch_::class])
                && --$levels === 0) {
                return $ancestor instanceof Stmt\Switch_ ? new Stmt\Break_($mutated->num, $mutated->getAttributes()) : $mutated;
            }
        }

        return $mutated;
    }

    /**
     * @param Node|list<Node> $mutated
     */
    private function unsupportedReason(Node $original, Node|array $mutated): ?string
    {
        foreach ($this->path as [$ancestor]) {
            if (self::isAnyOf($ancestor, self::CONST_CONTEXT)) {
                return 'const-context';
            }
        }

        $depth = count($this->path) - 1;

        if ($original instanceof Expr) {
            $parent = $this->path[$depth - 1][0] ?? null;
            // "break 2" and "continue 2" take an integer literal only
            if ($parent instanceof Stmt\Break_ || $parent instanceof Stmt\Continue_) {
                return 'const-context';
            }

            $fits = $mutated instanceof Expr
                && !$this->needsVariable($depth)
                && !self::continuesNullsafeChain($original, $parent)
                && !$parent instanceof InterpolatedString
                && !$parent instanceof Expr\ShellExec;

            return $fits ? null : 'shape';
        }

        if ($original instanceof Stmt) {
            $replacement = is_array($mutated) ? $mutated : [$mutated];
            $fits = $this->path[$depth][1]
                && !self::isAnyOf($original, self::DECLARATIONS)
                // a label would be declared twice once the statement is duplicated
                && (new NodeFinder())->findFirstInstanceOf([$original], Stmt\Label::class) === null;
            foreach ($replacement as $stmt) {
                $fits = $fits && $stmt instanceof Stmt && !self::isAnyOf($stmt, self::DECLARATIONS);
            }

            return $fits ? null : 'shape';
        }

        return 'shape';
    }

    /**
     * Whether the expression at the given path depth must stay a variable
     * (it is written to, referenced, or checked by isset/unset/empty/??).
     */
    private function needsVariable(int $depth): bool
    {
        if ($depth < 1) {
            return false;
        }

        $node = $this->path[$depth][0];
        $parent = $this->path[$depth - 1][0];

        return match (true) {
            $parent instanceof Expr\Assign, $parent instanceof Expr\AssignOp => $parent->var === $node,
            $parent instanceof Expr\BinaryOp\Coalesce => $parent->left === $node,
            $parent instanceof Expr\Empty_ => true,
            $parent instanceof Expr\AssignRef,
            $parent instanceof Expr\PreInc, $parent instanceof Expr\PreDec,
            $parent instanceof Expr\PostInc, $parent instanceof Expr\PostDec,
            $parent instanceof Expr\Isset_, $parent instanceof Stmt\Unset_,
            $parent instanceof Stmt\Global_ => true,
            $parent instanceof Stmt\Foreach_ => $parent->expr !== $node || $parent->byRef,
            $parent instanceof Arg => $parent->byRef || $this->mayBindByReference($node, $parent, $this->path[$depth - 2][0] ?? null),
            $parent instanceof ArrayItem => $parent->byRef || ($parent->value === $node && $this->needsVariable($depth - 2)),
            $parent instanceof Expr\ArrayDimFetch, $parent instanceof Expr\PropertyFetch,
            $parent instanceof Expr\NullsafePropertyFetch => $parent->var === $node && $this->needsVariable($depth - 1),
            $parent instanceof Expr\StaticPropertyFetch => $parent->class === $node && $this->needsVariable($depth - 1),
            default => false,
        };
    }

    /**
     * Whether $node, passed as $arg of $call, may be bound to a by-reference parameter. A switch around it
     * is a temporary value, which PHP refuses for such a parameter even when the original was accepted
     * (a call result is, with a notice), and a variable would lose its binding. Expressions PHP never
     * accepts there fail either way, so they are safe to wrap whatever the callee; for the others the
     * parameter must be known to be by value: a parameter of an internal function (by reflection) or of
     * a function the file declares. Methods, constructors and other functions are not known when the
     * file is compiled, so call results and variables passed to them stay unwrapped.
     */
    private function mayBindByReference(Expr $node, Arg $arg, ?Node $call): bool
    {
        $referenceable = $node instanceof Expr\Variable || $node instanceof Expr\ArrayDimFetch
            || $node instanceof Expr\PropertyFetch || $node instanceof Expr\StaticPropertyFetch
            || $node instanceof Expr\FuncCall || $node instanceof Expr\MethodCall
            || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall
            || $node instanceof Expr\New_;

        return $referenceable && $this->parameterByReference($arg, $call) !== false;
    }

    /**
     * Whether the parameter that receives $arg is by reference; null when the callee is not known.
     */
    private function parameterByReference(Arg $arg, ?Node $call): ?bool
    {
        if (!$call instanceof Expr\FuncCall || !$call->name instanceof Name || $arg->unpack) {
            return null;
        }

        $position = array_search($arg, $call->args, true);
        if ($position === false) {
            return null;
        }

        // What the name resolves to: a fully qualified name as written, an imported (`use function`) or
        // outside a namespace any name (resolvedName), or else a plain name in a namespace (namespacedName),
        // which at run time is the namespace's function if there is one, otherwise the global one.
        $name = $call->name;
        $resolved = $name->isFullyQualified() ? $name : $name->getAttribute('resolvedName');
        $inNamespace = $resolved === null ? $name->getAttribute('namespacedName') : null;
        $target = $resolved ?? $inNamespace;
        // A function of the file wins over an internal one of the same name, as it does at run time.
        $declared = $target instanceof Name ? $this->functions[$target->toLowerString()] ?? null : null;
        // A namespace's function declared elsewhere would win over the internal one too; that is not known
        // here, and assuming the internal one keeps plain calls like count() in a namespace supported.
        $global = match (true) {
            $resolved instanceof Name => count($resolved->getParts()) === 1 ? $resolved->getLast() : null,
            $inNamespace !== null => $name->isUnqualified() ? $name->getLast() : null,
            default => null,
        };
        if ($declared !== null) {
            $parameters = array_map(
                static fn (Param $p): array => ['name' => $p->var instanceof Expr\Variable ? $p->var->name : null, 'byRef' => $p->byRef, 'variadic' => $p->variadic],
                $declared->params,
            );
        } elseif ($global !== null && function_exists($global)
            && ($function = new \ReflectionFunction($global))->isInternal()) {
            $parameters = array_map(
                static fn (\ReflectionParameter $p): array => ['name' => $p->getName(), 'byRef' => $p->isPassedByReference(), 'variadic' => $p->isVariadic()],
                $function->getParameters(),
            );
        } else {
            return null;
        }

        if ($arg->name !== null) {
            foreach ($parameters as $parameter) {
                if ($parameter['name'] === $arg->name->toString()) {
                    return $parameter['byRef'];
                }
            }

            return null;
        }
        $last = end($parameters);

        return $parameters[$position]['byRef'] ?? ($last !== false && $last['variadic'] ? $last['byRef'] : false);
    }

    /**
     * Marks each statement with the line it starts on in the original, or for a function or class
     * the line of its keyword, which reflection reports even when attributes stand above it.
     *
     * @param array<Node> $stmts
     */
    private function markLines(array $stmts): void
    {
        foreach ($stmts as $stmt) {
            if (!$stmt instanceof Stmt || $stmt->getStartLine() < 1) {
                continue;
            }
            $line = $stmt->getStartLine();
            $keywords = match (true) {
                $stmt instanceof Stmt\ClassMethod, $stmt instanceof Stmt\Function_ => [T_FUNCTION],
                $stmt instanceof Stmt\ClassLike => [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM],
                default => [],
            };
            // Past the attributes, where `Foo::class` would read as the keyword.
            $attributes = $keywords === [] ? [] : $stmt->attrGroups;
            $from = $attributes === [] ? $stmt->getStartTokenPos() : end($attributes)->getEndTokenPos() + 1;
            for ($pos = $from; $keywords !== [] && $pos <= $stmt->getEndTokenPos(); $pos++) {
                if (in_array($this->tokens[$pos]->id, $keywords, true)) {
                    $line = $this->tokens[$pos]->line;
                    break;
                }
            }
            $stmt->setAttribute('comments', [...$stmt->getComments(), self::lineMarker($line)]);
        }
    }

    private static function lineMarker(int $line): Comment
    {
        return new Comment(sprintf(self::LINE_MARKER, $line));
    }

    /**
     * A copy of mutated code that prints without line breaks: no comments, and strings that span lines
     * (heredocs, nowdocs, literals with a line break) as double-quoted strings with escapes.
     *
     * @param Node|list<Node> $code
     * @return Node|list<Node>
     */
    private static function onOneLine(Node|array $code): Node|array
    {
        $copy = self::copy($code);
        $nodes = (new NodeFinder())->find(is_array($copy) ? $copy : [$copy], static fn (): bool => true);
        foreach ($nodes as $node) {
            $node->setAttribute('comments', []);
            $kind = $node->getAttribute('kind');
            $multiline = $node instanceof String_ && str_contains($node->value, "\n");
            if (($node instanceof String_ || $node instanceof InterpolatedString)
                && ($multiline || $kind === String_::KIND_HEREDOC || $kind === String_::KIND_NOWDOC)) {
                $node->setAttribute('kind', String_::KIND_DOUBLE_QUOTED);
            }
        }

        return $copy;
    }

    /**
     * A deep copy of the nodes; attributes are shared, since Infection's hold reflection objects.
     *
     * @template T of Node|array
     * @param T $code
     * @return T
     */
    private static function copy(Node|array $code): Node|array
    {
        if (is_array($code)) {
            return array_map(static fn (mixed $item): mixed => $item instanceof Node || is_array($item) ? self::copy($item) : $item, $code);
        }

        $copy = clone $code;
        foreach ($copy->getSubNodeNames() as $name) {
            if ($copy->$name instanceof Node || is_array($copy->$name)) {
                $copy->$name = self::copy($copy->$name);
            }
        }

        return $copy;
    }

    /**
     * Puts printed code back on the original lines: every line break between tokens becomes a space,
     * and each line marker is replaced by the line breaks that bring the code after it to its line.
     * Nothing printed adds line breaks the original does not have (line comments become block comments,
     * mutated code is on one line), so the code never runs past a marker's line.
     */
    private static function keepLines(string $code): string
    {
        $out = '';
        $line = 1;
        foreach (\PhpToken::tokenize($code) as $token) {
            $text = $token->text;
            if ($token->id === T_OPEN_TAG) {
                $text = rtrim($text) . ' ';
            } elseif ($token->id === T_WHITESPACE && str_contains($text, "\n")) {
                $text = ' ';
            } elseif ($token->id === T_COMMENT && sscanf($text, self::LINE_MARKER, $target) === 1 && $text === sprintf(self::LINE_MARKER, $target)) {
                $text = $target > $line ? str_repeat("\n", $target - $line) : ' ';
            } elseif ($token->id === T_COMMENT && (str_starts_with($text, '//') || str_starts_with($text, '#'))) {
                $text = '/*' . str_replace('*/', '* /', substr($text, str_starts_with($text, '//') ? 2 : 1)) . '*/';
            }
            $out .= $text;
            $line += substr_count($text, "\n");
        }

        return $out;
    }

    /**
     * Whether $node is a link of a chain that goes on in $parent and holds a `?->`: the `?->` skips the
     * rest of the chain when its object is null, and parentheses around $node would end the chain there.
     */
    private static function continuesNullsafeChain(Expr $node, ?Node $parent): bool
    {
        $continues = match (true) {
            $parent instanceof Expr\PropertyFetch, $parent instanceof Expr\NullsafePropertyFetch,
            $parent instanceof Expr\MethodCall, $parent instanceof Expr\NullsafeMethodCall,
            $parent instanceof Expr\ArrayDimFetch => $parent->var === $node,
            $parent instanceof Expr\StaticCall, $parent instanceof Expr\StaticPropertyFetch,
            $parent instanceof Expr\ClassConstFetch => $parent->class === $node,
            $parent instanceof Expr\FuncCall => $parent->name === $node,
            default => false,
        };

        for ($link = $node; $continues; $link = $link->var) {
            if ($link instanceof Expr\NullsafePropertyFetch || $link instanceof Expr\NullsafeMethodCall) {
                return true;
            }
            if (!$link instanceof Expr\PropertyFetch && !$link instanceof Expr\MethodCall && !$link instanceof Expr\ArrayDimFetch) {
                return false;
            }
        }

        return false;
    }

    private function enclosingProbe(): int
    {
        for ($i = count($this->path) - 1; $i >= 0; $i--) {
            $probe = $this->path[$i][0]->getAttribute(self::PROBE);
            if ($probe !== null) {
                return $probe;
            }
        }

        return 0;
    }

    private function newProbe(): int
    {
        if (++$this->probeCount >= self::SLOT_SIZE) {
            throw new OverflowException(sprintf('More than %d statements in one file.', self::SLOT_SIZE - 1));
        }

        return $this->slot * self::SLOT_SIZE + $this->probeCount;
    }

    /** The unified diff of the original and the mutated lines of a site, as MutantRecord::$diff holds it. */
    public function diff(string $code, MutationSite $site): string
    {
        $lineStart = strrpos(substr($code, 0, $site->startPos), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $lineEnd = strpos($code, "\n", $site->endPos + 1);
        $lineEnd = $lineEnd === false ? strlen($code) : $lineEnd;

        $original = substr($code, $lineStart, $lineEnd - $lineStart);
        $mutated = substr($code, $lineStart, $site->startPos - $lineStart)
            . $this->print($site->mutated)
            . substr($code, $site->endPos + 1, $lineEnd - $site->endPos - 1);

        $diff = "--- Original\n+++ New\n@@ @@\n";
        foreach (explode("\n", $original) as $line) {
            $diff .= '-' . $line . "\n";
        }
        if (trim($mutated) !== '') {
            foreach (explode("\n", $mutated) as $line) {
                $diff .= '+' . $line . "\n";
            }
        }

        return $diff;
    }

    /**
     * @param Node|list<Node> $code
     */
    private function print(Node|array $code): string
    {
        return $code instanceof Expr ? $this->printer->prettyPrintExpr($code) : $this->printer->prettyPrint(is_array($code) ? $code : [$code]);
    }

    /**
     * `M::$r[id1] = M::$r[id2] = false`: records the mutants as reached and is false, so it can
     * sit in a condition.
     *
     * @param non-empty-list<int> $ids
     */
    private function hitMark(array $ids): Expr
    {
        $mark = new Expr\ConstFetch(new Name('false'));
        foreach (array_reverse($ids) as $id) {
            $mark = new Expr\Assign($this->marks(new Int_($id)), $mark);
        }

        return $mark;
    }

    /** `M::$r[-P] = true`: records the probe as reached. */
    private function probeMark(int $probe): Expr
    {
        return new Expr\Assign($this->marks(new Int_(-$probe)), new Expr\ConstFetch(new Name('true')));
    }

    /**
     * `M::$r[key]`; inside a function, which may turn it into `$__strain[key]` when it is left.
     */
    private function marks(Expr $key): Expr\ArrayDimFetch
    {
        $mark = new Expr\ArrayDimFetch(new Expr\StaticPropertyFetch(new FullyQualified(self::SWITCH_CLASS), 'r'), $key);
        if ($this->frames !== []) {
            $this->frames[count($this->frames) - 1][1][] = $mark;
        }

        return $mark;
    }

    /** `M::$id === id && (M::$reached = true)`: the mutant is active, and is marked as reached then. */
    private function isActive(int $id): Expr
    {
        return new Expr\BinaryOp\BooleanAnd(new Expr\BinaryOp\Identical($this->activeId(), new Int_($id)), $this->reachedMark());
    }

    /** `M::$reached = true`: the active mutant's code runs. */
    private function reachedMark(): Expr
    {
        return new Expr\Assign(new Expr\StaticPropertyFetch(new FullyQualified(self::SWITCH_CLASS), 'reached'), new Expr\ConstFetch(new Name('true')));
    }

    private function activeId(): Expr
    {
        return new Expr\StaticPropertyFetch(new FullyQualified(self::SWITCH_CLASS), 'id');
    }

    /**
     * @param list<class-string> $classes
     */
    private static function isAnyOf(Node $node, array $classes): bool
    {
        foreach ($classes as $class) {
            if ($node instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private static function key(string $class, int $start, int $end): string
    {
        return $class . ':' . $start . ':' . $end;
    }
}
