<?php

declare(strict_types=1);

namespace Strain\Compiler;

use Infection\Logger\MutationGeneration\PsrMutationGenerationDiagnosticLogger;
use Infection\Mutator\MutatorFactory;
use Infection\Mutator\MutatorResolver;
use Infection\Mutator\NodeMutationGenerator;
use Infection\PhpParser\NodeTraverserFactory;
use Infection\PhpParser\Visitor\MutationCollectorVisitor;
use Infection\Source\MatcherLine\NullSourceLineMatcher;
use Infection\TestFramework\Tracing\Trace\EmptyTrace;
use Infection\TestFramework\Tracing\Trace\LineRangeCalculator;
use PhpParser\Node;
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

    /**
     * @param array<string, mixed> $mutatorSettings content of the "mutators" key of infection.json5
     */
    public function __construct(array $mutatorSettings)
    {
        $this->parser = (new ParserFactory())->createForHostVersion();

        $resolved = (new MutatorResolver())->resolve($mutatorSettings);
        $this->mutators = (new MutatorFactory())->create($resolved, false);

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
