<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Runtime switch of the rewritten code: `M::$id` is the active mutant (0 = none). The record
 * variant writes what it reached straight into `M::$r`, which `take()` reads and empties.
 */
final class M
{
    public static int $id = 0;

    /**
     * What the record variant reached: key N > 0 is a hit of mutant N (value false, so a write
     * of it can sit in a condition), key -P is probe P (value true). Left untyped on purpose:
     * functions bind a local reference to it, and an untyped static is faster to write through.
     *
     * @var array<int, bool>
     */
    public static $r = [];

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

    /**
     * The hits and probes (as positive numbers) reached since the last call, each ascending,
     * and empties the array. The array is emptied by assigning to the property, which writes
     * through a reference bound to it earlier (`$x = &M::$r`), so such a reference keeps
     * writing into what the next call sees.
     *
     * @return array{hits: list<int>, probes: list<int>}
     */
    public static function take(): array
    {
        $keys = array_keys(self::$r);
        self::$r = [];
        sort($keys);
        $hits = [];
        $probes = [];
        foreach ($keys as $key) {
            if ($key > 0) {
                $hits[] = $key;
            } else {
                $probes[] = -$key;
            }
        }

        return ['hits' => $hits, 'probes' => array_reverse($probes)];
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
