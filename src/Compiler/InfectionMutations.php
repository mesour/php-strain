<?php

declare(strict_types=1);

namespace Strain\Compiler;

use Infection\Differ\DiffSourceCodeMatcher;
use Infection\Logger\MutationGeneration\PsrMutationGenerationDiagnosticLogger;
use Infection\Mutator\MutatorFactory;
use Infection\Mutator\MutatorResolver;
use Infection\Mutator\NodeMutationGenerator;
use Infection\PhpParser\NodeTraverserFactory;
use Infection\PhpParser\Visitor\MutationCollectorVisitor;
use Infection\PhpParser\Visitor\NameResolverFactory;
use Infection\Source\MatcherLine\NullSourceLineMatcher;
use Infection\TestFramework\Tracing\Trace\EmptyTrace;
use Infection\TestFramework\Tracing\Trace\LineRangeCalculator;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Psr\Log\NullLogger;
use LogicException;
use SplFileInfo;

/**
 * The only bridge to Infection: produces mutation sites for a PHP file using
 * Infection's own mutators, node filters and ignore annotations.
 */
final class InfectionMutations
{
    private readonly Parser $parser;

    /** @var array<string, \Infection\Mutator\Mutator<Node>> */
    private readonly array $mutators;

    private readonly NodeTraverserFactory $traverserFactory;

    /** @var array<string, list<string>> mutator name => its ignoreSourceCodeByRegex, the global ones included */
    private readonly array $ignoreSourceCode;

    private readonly DiffSourceCodeMatcher $diffMatcher;

    /**
     * @param array<string, mixed> $mutatorSettings content of the "mutators" key of infection.json5
     */
    public function __construct(array $mutatorSettings)
    {
        $this->parser = (new ParserFactory())->createForHostVersion();

        $resolved = (new MutatorResolver())->resolve($mutatorSettings);
        $this->mutators = (new MutatorFactory())->create($resolved, false);

        // As Infection's ConfigurationFactory builds the map its runner checks.
        $ignoreSourceCode = [];
        foreach ($resolved as $class => $settings) {
            if (array_key_exists('ignoreSourceCodeByRegex', $settings)) {
                $ignoreSourceCode[MutatorFactory::getMutatorNameForClassName($class)] = array_values(array_unique((array) $settings['ignoreSourceCodeByRegex']));
            }
        }
        $this->ignoreSourceCode = $ignoreSourceCode;
        $this->diffMatcher = new DiffSourceCodeMatcher();

        $this->traverserFactory = new NodeTraverserFactory(
            new NullSourceLineMatcher(),
            new LineRangeCalculator(),
            false, // tests are not tracked here, so every node counts as covered
            new PsrMutationGenerationDiagnosticLogger(new NullLogger(), false),
            array_keys($this->mutators),
            [],
        );
    }

    /**
     * @return list<MutationSite> in the order Infection emits them
     */
    public function forFile(string $absPath, string $code): array
    {
        $nodes = $this->parser->parse($code) ?? [];
        $tokens = $this->parser->getTokens();
        // The file need not exist on disk, so getRealPath() is pinned to the given path.
        $sourceFile = new class ($absPath) extends SplFileInfo {
            public function getRealPath(): string
            {
                return $this->getPathname();
            }
        };

        $this->declareMissingClassLikes($nodes);

        $this->traverserFactory
            ->createEnrichmentTraverser($sourceFile, new EmptyTrace($sourceFile))
            ->traverse($nodes);

        $collector = new MutationCollectorVisitor(new NodeMutationGenerator(
            $this->mutators,
            $absPath,
            $nodes,
            $tokens,
            $code,
        ));

        $this->traverserFactory->createMutationTraverser($collector)->traverse($nodes);

        $sites = [];

        foreach ($collector->getMutations() as $mutation) {
            $mutated = $this->removalAsList($mutation->getMutatedNode()->unwrap());

            $sites[] = new MutationSite(
                $mutation->getMutatorName(),
                $mutation->getMutatedNodeClass(),
                $mutation->getOriginalStartFilePosition(),
                $mutation->getOriginalEndFilePosition(),
                $mutation->getOriginalStartingLine(),
                $mutated,
            );
        }

        return $sites;
    }

    /** @return list<string> names of the mutators the settings enable */
    public function mutatorNames(): array
    {
        return array_keys($this->mutators);
    }

    /**
     * Whether Infection ignores the mutant by `ignoreSourceCodeByRegex` or `global-ignoreSourceCodeByRegex`:
     * its runner matches each regex against the mutant's diff with its own matcher, as done here.
     *
     * @param string $diff the mutant's unified diff, see MutantRecord::$diff
     */
    public function ignoresSourceCode(string $mutatorName, string $diff): bool
    {
        foreach ($this->ignoreSourceCode[$mutatorName] ?? [] as $regex) {
            if ($this->diffMatcher->matches($diff, $regex)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Infection reflects the class, enum or trait around each method (for the visibility mutators and
     * for `ignore` rules naming a class). It runs inside the project and can load the project's classes;
     * this compiler does not load them, and Infection's fallback for a type it cannot load throws for
     * enums and traits and for classes whose parent cannot be loaded either. So every such type of the
     * file, and the parent of every anonymous class, is declared here as an empty type of the same kind,
     * name and modifiers. Reflection then gives the right name; what it cannot know is the members of the
     * parents and interfaces, as with Infection's own fallback.
     *
     * @param list<Node> $nodes
     */
    private function declareMissingClassLikes(array $nodes): void
    {
        // The same resolver Infection's traversal uses, so running it once more there changes nothing.
        (new NodeTraverser(NameResolverFactory::create()))->traverse($nodes);

        foreach ((new NodeFinder())->findInstanceOf($nodes, Node\Stmt\ClassLike::class) as $node) {
            if ($node->namespacedName !== null) {
                $modifiers = $node instanceof Node\Stmt\Class_
                    ? ($node->isFinal() ? 'final ' : '') . ($node->isAbstract() ? 'abstract ' : '') . ($node->isReadonly() ? 'readonly ' : '')
                    : '';
                $kind = match (true) {
                    $node instanceof Node\Stmt\Enum_ => 'enum',
                    $node instanceof Node\Stmt\Trait_ => 'trait',
                    $node instanceof Node\Stmt\Interface_ => 'interface',
                    default => 'class',
                };
                self::declareEmpty($node->namespacedName->toString(), $modifiers . $kind);
            } elseif ($node instanceof Node\Stmt\Class_ && $node->extends?->getAttribute('resolvedName') instanceof Node\Name) {
                self::declareEmpty($node->extends->getAttribute('resolvedName')->toString(), 'class');
            }
        }
    }

    private static function declareEmpty(string $name, string $declaration): void
    {
        if (class_exists($name) || interface_exists($name, false) || trait_exists($name, false)) {
            return;
        }

        $separator = strrpos($name, '\\');
        $namespace = $separator === false ? '' : substr($name, 0, $separator);
        $short = $separator === false ? $name : substr($name, $separator + 1);
        eval(sprintf('namespace %s { %s %s {} }', $namespace, $declaration, $short));
    }

    /**
     * An int from Infection is a php-parser traversal signal: the node is removed
     * (REMOVE_NODE) or replaced with nothing (REPLACE_WITH_NULL). Both become an empty list.
     *
     * @param int|Node|list<Node> $mutated
     * @return Node|list<Node>
     */
    private function removalAsList(int|Node|array $mutated): Node|array
    {
        if (!is_int($mutated)) {
            return $mutated;
        }

        if ($mutated === NodeVisitor::REMOVE_NODE || $mutated === NodeVisitor::REPLACE_WITH_NULL) {
            return [];
        }

        throw new LogicException(sprintf('Unexpected php-parser signal %d returned by a mutator.', $mutated));
    }
}
