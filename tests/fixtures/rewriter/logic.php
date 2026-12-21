<?php
// Comparisons, logical operators, coalescing, instanceof and boolean literals.
class F
{
    public static function f($a, $b, $c)
    {
        $r = [];
        $r[] = $a == $b;
        $r[] = $a != $c;
        $r[] = $a < $b;
        $r[] = $a <= $c;
        $r[] = $a >= $b;
        $r[] = !($a === $c);
        $r[] = ($a > 1 && $b < 4) || ($c >= 2 && $a !== $b);
        $r[] = ($a > 1 and $b > 1);
        $r[] = ($a > 1 or $c > 1);
        $o = $a > 2 ? new \ArrayObject([]) : null;
        $r[] = $o instanceof \ArrayObject;
        $m = ['k' => $a];
        $r[] = $m['x'] ?? $b;
        $m['y'] ??= $c;
        $r[] = $m;
        $r[] = [true, false];
        $r[] = self::pair($a, $b);
        $big = $a > 2;
        $small = $b < 2;
        $r[] = $big && $small;
        $r[] = $big || self::isBig($c);
        return $r;
    }

    private static function isBig(int $x): bool
    {
        return $x > 2;
    }

    private static function pair(int $a, int $b): array
    {
        $pair = [$a, $b];
        return $pair;
    }
}
