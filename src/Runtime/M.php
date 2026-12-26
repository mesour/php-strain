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

    /** Set by the mutate variant when it runs the code of the active mutant; ForkRunner's children start with false. */
    public static bool $reached = false;

    /**
     * What the record variant reached: key N > 0 is a hit of mutant N (value false, so a write
     * of it can sit in a condition), key -P is probe P (value true). Left untyped on purpose:
     * functions bind a local reference to it, and an untyped static is faster to write through.
     *
     * @var array<int, bool>
     */
    public static $r = [];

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
}
