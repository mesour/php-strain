<?php
// Functions whose record variant writes its marks through a local reference to M::$r: methods,
// static methods, closures with use (by value and by reference), by-reference parameters, a
// constructor with promoted parameters and a generator; and functions that read their own
// variables (get_defined_vars, compact), which keep the static form.
class F
{
    private array $log = [];

    public function __construct(private int $base = 0, public readonly string $name = 'f')
    {
        $this->log[] = $base + 1;
        $this->log[] = strlen($name);
    }

    public static function f($a, $b, $c)
    {
        $r = [];
        $o = new self($a, "n$b");
        $r[] = $o->scaled($b);
        $r[] = $o->log;
        $r[] = self::bump($a, $c);
        $total = 0;
        $add = function (int $x) use (&$total, $c): int {
            $total += $x + $c;
            return $total * 2;
        };
        $r[] = [$add($a), $add($b), $total];
        $r[] = iterator_to_array(self::steps($a, $b));
        $r[] = self::own($a, $b);
        $r[] = (function () use ($a) {
            $y = $a - 1;
            return [$y, get_defined_vars()];
        })();
        $r[] = array_map(fn ($x) => $x > $b ? $x - 1 : $x + 1, [$a, $b, $c]);
        if ($c > 2) {
            throw new \DomainException('c is ' . ($c * 2));
        }
        return $r;
    }

    public function scaled(int $x): int
    {
        $y = $x * $this->base;
        return $y > 3 ? $y - 3 : $y + 3;
    }

    private static function bump(int &$x, int $by): array
    {
        $x += $by;
        $before = $x;
        $x = $x * 2;
        return [$before, $x];
    }

    private static function steps(int $from, int $to): \Generator
    {
        yield 'a' => $from * 2;
        if ($from < $to) {
            yield 'b' => $to - $from;
        }
        yield 'end' => $from + $to;
    }

    private static function own(int $a, int $b): array
    {
        $sum = $a + $b;
        $vars = get_defined_vars();
        $names = compact('a', 'sum');
        return [$vars, $names];
    }
}
