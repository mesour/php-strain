<?php
// Loops, branches, switch, match, try/catch/finally, throw and early returns. Every loop has a guard,
// so a mutant that breaks its condition or its step ends anyway (only one mutant is active at a time).
// pick() has a break inside a switch, in a loop and outside one, which Infection mutates into a continue.
class F
{
    public static function f($a, $b, $c)
    {
        $r = [];
        $s = 0;
        for ($i = 0; $i < 3; $i++) {
            if ($i > 9 || $i < -9) {
                break;
            }
            $s += $i;
        }
        $r[] = $s;
        foreach ([1, 2, 3, 4] as $v) {
            if ($v === $b) {
                continue;
            }
            if ($v > 3) {
                break;
            }
            $s += $v;
        }
        $r[] = $s;
        $n = $a;
        $guard = 0;
        while ($n > 0) {
            $n -= 2;
            if (++$guard > 20) {
                break;
            }
        }
        $r[] = $n;
        $k = 0;
        $guard = 0;
        do {
            $k++;
            if (++$guard > 20) {
                break;
            }
        } while ($k < $c);
        $r[] = $k;
        $big = $a > 3;
        if ($big) {
            $r[] = 'big';
        } elseif (self::isMid($a)) {
            $r[] = 'mid';
        } else {
            $r[] = 'small';
        }
        switch ($b) {
            case 0:
            case 3:
                $r[] = 'zero or three';
                break;
            default:
                $r[] = 'other';
        }
        $r[] = match (true) {
            $c > 3 => 'c big',
            $c > 0 => 'c some',
            default => 'c none',
        };
        $r[] = self::guarded($a, $b);
        $r[] = self::classify($c);
        $r[] = self::pick($a, $b);
        return $r;
    }

    private static function guarded(int $a, int $b): string
    {
        $log = '';
        try {
            if ($a === $b) {
                throw new \InvalidArgumentException('same');
            }
            $log .= 'ok';
        } catch (\InvalidArgumentException | \DomainException $e) {
            $log .= 'invalid:' . $e->getMessage();
        } catch (\LogicException $e) {
            $log .= 'logic';
        } finally {
            $log .= ':done';
        }
        return $log;
    }

    private static function pick(int $a, int $b): array
    {
        $picked = [];
        foreach ([1, 2, 3] as $v) {
            switch ($v % 2) {
                case 0:
                    if ($v > $a) {
                        break;
                    }
                    $picked[] = 'even';
                    break;
                default:
                    $picked[] = 'odd';
            }
            $picked[] = $v;
        }
        switch ($b) {
            case 1:
            case 5:
                if ($a > 0) {
                    break;
                }
                $picked[] = 'one or five';
        }
        return $picked;
    }

    private static function isMid(int $a): bool
    {
        return $a > 1;
    }

    private static function classify(int $c): string
    {
        if ($c > 2) {
            return 'many';
        }
        return 'few';
    }
}
