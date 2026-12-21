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
use PhpParser\Node\Scalar\Int_;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Psr\Log\NullLogger;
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
            $mutated = $mutation->getMutatedNode()->unwrap();

            $sites[] = new MutationSite(
                $mutation->getMutatorName(),
                $mutation->getMutatedNodeClass(),
                $mutation->getOriginalStartFilePosition(),
                $mutation->getOriginalEndFilePosition(),
                $mutation->getOriginalStartingLine(),
                is_int($mutated) ? new Int_($mutated) : $mutated,
            );
        }

        return $sites;
    }
}
