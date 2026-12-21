<?php

declare(strict_types=1);

namespace Strain\Compiler;

use JsonSerializable;

/**
 * One mutant of a rewritten file, as stored in the manifest.
 */
final class MutantRecord implements JsonSerializable
{
    public const OK = 'ok';
    public const UNSUPPORTED = 'unsupported';

    public function __construct(
        public readonly int $id,
        public readonly string $file,
        public readonly int $line,
        public readonly string $mutator,
        public readonly int $probe,          // probe of the nearest enclosing statement, 0 when there is none
        public readonly string $state,       // self::OK | self::UNSUPPORTED
        public readonly ?string $reason,     // only for self::UNSUPPORTED
        public readonly string $diff,        // unified diff of the original and the mutated line
    ) {
    }

    /**
     * @return array{id: int, file: string, line: int, mutator: string, probe: int, state: string, reason: ?string, diff: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'file' => $this->file,
            'line' => $this->line,
            'mutator' => $this->mutator,
            'probe' => $this->probe,
            'state' => $this->state,
            'reason' => $this->reason,
            'diff' => $this->diff,
        ];
    }
}
