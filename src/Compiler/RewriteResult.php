<?php

declare(strict_types=1);

namespace Strain\Compiler;

/**
 * Both rewritten variants of one source file and its mutants.
 */
final class RewriteResult
{
    /**
     * @param list<MutantRecord> $mutants in the order of the mutation sites
     */
    public function __construct(
        public readonly string $recordCode,
        public readonly string $mutateCode,
        public readonly array $mutants,
    ) {
    }
}
