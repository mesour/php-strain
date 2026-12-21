<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Runtime switch of the rewritten code: `M::$id` is the active mutant (0 = none),
 * `hit()` records which mutants' code was reached, `probe()` records reached probes.
 */
final class M
{
    public static int $id = 0;

    /** @var array<int, true> */
    private static array $hits = [];

    /** @var array<int, true> */
    private static array $probes = [];

    /** Records the ids as reached; always false so it can sit in a condition. */
    public static function hit(int ...$ids): bool
    {
        foreach ($ids as $id) {
            self::$hits[$id] = true;
        }

        return false;
    }

    public static function probe(int $p): void
    {
        self::$probes[$p] = true;
    }

    /** @return list<int> */
    public static function takeHits(): array
    {
        $hits = array_keys(self::$hits);
        self::$hits = [];

        return $hits;
    }

    /** @return list<int> */
    public static function takeProbes(): array
    {
        $probes = array_keys(self::$probes);
        self::$probes = [];

        return $probes;
    }
}
