<?php

declare(strict_types=1);

namespace Strain\Compiler;

use PhpParser\Node;

/**
 * One place in a source file where a mutator can replace the original code.
 */
final class MutationSite
{
    /**
     * @param Node|list<Node> $mutated replacement for the original node; an empty list removes it
     */
    public function __construct(
        public readonly string $mutatorName,
        public readonly string $nodeClass,
        public readonly int $startPos,
        public readonly int $endPos,
        public readonly int $startLine,
        public readonly Node|array $mutated,
    ) {
    }
}
