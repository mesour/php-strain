<?php
// Objects, fluent calls, static and nullsafe calls, closures, arrow functions, generators,
// destructuring and spreads.
class F
{
    public int $calls = 0;

    public ?F $next = null;

    public static function f($a, $b, $c)
    {
        $r = [];
        $o = new self();
        $o->touch();
        $o->add($a)->add($b);
        $r[] = $o->calls;
        $copy = clone $o;
        $copy->touch();
        $r[] = [$o->calls, $copy->calls];
        $o->next = $a > 1 ? new self() : null;
        $r[] = $o->next?->add($c)?->calls;
        $r[] = $o->next?->calls;
        $o->next?->touch();
        $r[] = ['calls' => $o->calls];
        $r[] = $o->same() === $o;
        $r[] = [self::number($a), self::lower('AbC'), self::maybe($b)?->getArrayCopy(), self::shared($c)];
        $r[] = self::twice($a) + static::twice($b);
        $r[] = self::make($c)->getArrayCopy();
        $scale = 3;
        $closure = function (int $x) use ($scale): int {
            return $x * $scale + 1;
        };
        $arrow = fn (int $x): int => $x - $scale;
        $r[] = [$closure($a), $arrow($b)];
        $r[] = iterator_to_array(self::numbers($a, $c));
        [$first, $second] = [$a + 1, $b - 1];
        ['k' => $keyed] = ['k' => $c * 2];
        $r[] = [$first, $second, $keyed];
        $more = [$a, $b];
        $r[] = [...$more, $c];
        $spread = [...$more];
        $r[] = $spread;
        $r[] = [$a => $b, 'c' => $c];
        return $r;
    }

    public function touch(): void
    {
        $this->calls++;
    }

    public function add(int $n): self
    {
        $this->calls += $n;
        return $this;
    }

    public function same(): ?self
    {
        return $this;
    }

    private static function number(int $a)
    {
        if ($a > 2) {
            return -5;
        }
        return 1.5;
    }

    private static function lower(string $s): ?string
    {
        return strtolower($s);
    }

    private static function maybe(int $b): ?\ArrayObject
    {
        return new \ArrayObject([$b]);
    }

    protected static function shared(int $c): int
    {
        return $c + 1;
    }

    private static function twice(int $x): int
    {
        return $x * 2;
    }

    private static function make(int $c): \ArrayObject
    {
        return new \ArrayObject([$c]);
    }

    private static function numbers(int $a, int $c): \Generator
    {
        foreach ([1, 2] as $k => $v) {
            yield $k => $v + $a;
        }
        yield $c => $a;
    }
}
