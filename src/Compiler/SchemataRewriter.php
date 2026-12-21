<?php

declare(strict_types=1);

namespace Strain\Compiler;

use OverflowException;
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
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * Embeds every mutant of a file as a runtime switch on \Strain\Runtime\M.
 *
 * Produces two variants of the file: the record variant reports which switches
 * and statements were reached and never mutates; the mutate variant runs the
 * mutant whose id is in M::$id. Sites that cannot be switched are left as they
 * are and reported as unsupported.
 */
final class SchemataRewriter
{
    public const SLOT_SIZE = 65536;

    private const SWITCH_CLASS = 'Strain\Runtime\M';

    private const PROBE = 'strainProbe';

    /** Nodes whose content must be a constant expression, so no switch can live inside them. */
    private const CONST_CONTEXT = [
        Param::class, Stmt\ClassConst::class, Const_::class, Stmt\Property::class,
        AttributeGroup::class, Stmt\EnumCase::class, Stmt\Static_::class, Stmt\Declare_::class,
    ];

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

    private int $slot = 0;

    private int $probeCount = 0;

    /** @var list<array{Node, bool}> nodes from the root to the current one, each with "sits in a statement block" */
    private array $path = [];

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
        $this->probeCount = 0;
        $this->path = [];

        $stmts = $this->walkBlock($this->parser->parse($code) ?? []);

        return $this->printer->prettyPrintFile($stmts);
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
            if ($this->record && $probe !== null) {
                $out[] = new Stmt\Expression($this->call('probe', [$probe]));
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

        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->$name;
            if ($child instanceof Node) {
                $node->$name = $this->walk($child, false);
            } elseif (is_array($child)) {
                $node->$name = $name === 'stmts' && !$node instanceof Stmt\ClassLike
                    ? $this->walkBlock($child)
                    : $this->walkList($child);
            }
        }

        $result = $this->switchSites($node);
        array_pop($this->path);

        return $result;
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
            $reason = $this->unsupportedReason($node, $this->sites[$i]->mutated);
            if ($reason !== null) {
                $this->reasons[$i] = $reason;
            } else {
                $mutants[$this->ids[$i]] = $this->sites[$i]->mutated;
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
            return new Expr\Ternary($this->call('hit', array_keys($mutants)), new Expr\ConstFetch(new Name('null')), $original);
        }

        if (count($mutants) === 1) {
            return new Expr\Ternary($this->isActive(array_key_first($mutants)), $mutants[array_key_first($mutants)], $original);
        }

        $arms = [];
        foreach ($mutants as $id => $mutated) {
            $arms[] = new MatchArm([new Int_($id)], $mutated);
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
            return [new Stmt\Expression($this->call('hit', array_keys($mutants))), $original];
        }

        $branches = [];
        foreach ($mutants as $id => $mutated) {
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
            $parent instanceof Arg => $parent->byRef,
            $parent instanceof ArrayItem => $parent->byRef || ($parent->value === $node && $this->needsVariable($depth - 2)),
            $parent instanceof Expr\ArrayDimFetch, $parent instanceof Expr\PropertyFetch,
            $parent instanceof Expr\NullsafePropertyFetch => $parent->var === $node && $this->needsVariable($depth - 1),
            $parent instanceof Expr\StaticPropertyFetch => $parent->class === $node && $this->needsVariable($depth - 1),
            default => false,
        };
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

    private function diff(string $code, MutationSite $site): string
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
     * @param list<int> $numbers
     */
    private function call(string $method, array $numbers): Expr\StaticCall
    {
        return new Expr\StaticCall(
            new FullyQualified(self::SWITCH_CLASS),
            $method,
            array_map(fn (int $n) => new Arg(new Int_($n)), $numbers),
        );
    }

    private function isActive(int $id): Expr
    {
        return new Expr\BinaryOp\Identical($this->activeId(), new Int_($id));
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
