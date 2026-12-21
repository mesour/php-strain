<?php
// Arithmetic, bitwise, assignment operators, casts and number literals.
class F
{
    public static function f($a, $b, $c)
    {
        $r = [];
        $r[] = $a + $b - $c * 2;
        $r[] = intdiv($a + 7, 2) % 3;
        $r[] = $b !== 0 ? $a / $b : 0;
        $r[] = $a ** 2;
        $r[] = ($a & 6) | ($b ^ 3);
        $r[] = ~$c;
        $r[] = ($a << 2) >> 1;
        $r[] = -5 + $a;
        $r[] = -1.5 * $b;
        $r[] = 1.0 + $c;
        $r[] = 0.0 - $c;
        $x = $a;
        $x += 2;
        $x -= 1;
        $x *= 3;
        $r[] = $x;
        $y = $b + 10;
        $y /= 2;
        $r[] = $y;
        $z = $c + 9;
        $z %= 4;
        $z **= 2;
        $r[] = $z;
        $r[] = (int) '7' + (float) $a + (int) (bool) $b;
        $r[] = (string) $a . 'x' . $b;
        $r[] = (array) $c;
        $r[] = json_encode((array) (object) ['k' => $a]);
        $r[] = $a <=> $b;
        $r[] = round($a / 3, 1) + floor(1.5) + ceil(0.2);
        $i = $a;
        $i++;
        $i--;
        ++$i;
        --$i;
        $r[] = $i;
        return $r;
    }
}
