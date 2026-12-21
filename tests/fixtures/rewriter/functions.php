<?php
// Calls of the functions Infection's mutators unwrap or replace.
class F
{
    public static function f($a, $b, $c)
    {
        $list = [$a, $b, $c, $a];
        $assoc = ['A' => $a, 'B' => $b];
        $cmp = static fn ($x, $y) => $x <=> $y;
        $r = [];
        $r[] = array_change_key_case($assoc);
        $r[] = array_chunk($list, 2);
        $r[] = array_column([['k' => $a], ['k' => $b]], 'k');
        $r[] = array_combine(['x', 'y'], [$a, $b]);
        $r[] = array_diff($list, [$b]);
        $r[] = array_diff_assoc($list, [$a]);
        $r[] = array_diff_key($assoc, ['A' => 1]);
        $r[] = array_diff_uassoc($list, [$a], $cmp);
        $r[] = array_diff_ukey($assoc, ['B' => 1], $cmp);
        $r[] = array_filter($list);
        $r[] = array_flip($list);
        $r[] = array_intersect($list, [$c]);
        $r[] = array_intersect_assoc($list, [$a]);
        $r[] = array_intersect_key($assoc, ['A' => 1]);
        $r[] = array_intersect_uassoc($list, [$a], $cmp);
        $r[] = array_intersect_ukey($assoc, ['B' => 1], $cmp);
        $r[] = array_keys($assoc);
        $r[] = array_map(static fn ($x) => $x * 2, $list);
        $r[] = array_merge($list, [$c]);
        $r[] = array_merge_recursive($assoc, ['A' => $c]);
        $r[] = array_pad($list, 6, 0);
        $r[] = array_reduce($list, static fn ($carry, $x) => $carry + $x, 0);
        $r[] = array_replace($list, [1 => $c]);
        $r[] = array_replace_recursive($assoc, ['B' => $c]);
        $r[] = array_reverse($list);
        $r[] = array_slice($list, 1);
        $spliced = $list;
        $r[] = array_splice($spliced, 1, 2);
        $r[] = array_udiff($list, [$b], $cmp);
        $r[] = array_udiff_assoc($list, [$a], $cmp);
        $r[] = array_udiff_uassoc($list, [$a], $cmp, $cmp);
        $r[] = array_uintersect($list, [$c], $cmp);
        $r[] = array_uintersect_assoc($list, [$a], $cmp);
        $r[] = array_uintersect_uassoc($list, [$a], $cmp, $cmp);
        $r[] = array_unique($list);
        $r[] = array_values($assoc);
        $r[] = array_all($list, static fn ($x) => $x >= 0);
        $r[] = array_any($list, static fn ($x) => $x > 4);
        $text = " Mixed Case $a ";
        $r[] = lcfirst($text);
        $r[] = ltrim($text);
        $r[] = rtrim($text);
        $r[] = str_ireplace('case', 'X', $text);
        $r[] = str_repeat('ab', $b);
        $r[] = str_replace('Mixed', 'Y', $text);
        $r[] = strrev($text);
        $r[] = str_shuffle('aaa');
        $r[] = strtolower($text);
        $r[] = strtoupper($text);
        $r[] = substr($text, 1, 3);
        $r[] = trim($text);
        $r[] = ucfirst($text);
        $r[] = ucwords($text);
        $r[] = mb_strlen($text);
        $r[] = mb_strtoupper($text);
        $r[] = preg_match('/^ mixed/i', $text, $matches);
        $r[] = $matches;
        $r[] = preg_match('/case \d+ $/', $text);
        $r[] = preg_quote("a.b$a");
        $sorted = $list;
        sort($sorted);
        $r[] = $sorted;
        $r[] = self::bc($a);
        return $r;
    }

    private static function bc(int $a): string
    {
        try {
            return bcadd((string) $a, '2');
        } catch (\Error) {
            return 'no bcmath';
        }
    }
}
