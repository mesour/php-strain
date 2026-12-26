<?php

declare(strict_types=1);

// Usage: php bench/compare.php <infection.json> <strain.json> [<strain manifest.json>]
//
// Compares two JSON reports in Infection's format mutant by mutant and prints: mutants only in
// Infection, only in php-strain, common ones, the state agreement on the common ones and every
// difference as `file:line mutator infection→strain`. The optional manifest (<tmp-dir>/cache/manifest.json
// of the php-strain run) tells which of Infection's mutants php-strain generated but skipped
// (unsupported, with the reason), because its JSON report, like Infection's, lists no skipped mutants.
//
// A mutant's identity is its file (relative to the project, whatever the mount point), its line, its
// mutator and its diff: two mutants pair when their diffs are equal after normalisation (the removed and
// added lines, whitespace collapsed) or make the same change of code tokens (change(), PAIRING_STEPS).
// Nothing is paired by position. See bench/README.md.

const STATE_BY_LIST = [
    'killed' => 'killed',
    'killedByStaticAnalysis' => 'killed',
    'escaped' => 'escaped',
    'timeouted' => 'timeout',
    'errored' => 'error',
    'syntaxErrors' => 'error',
    'uncovered' => 'uncovered',
    'ignored' => 'ignored',
];

/**
 * @return list<array{file: string, line: int, mutator: string, diff: string, state: string, reason: ?string}>
 */
function readReport(string $path): array
{
    $data = json_decode((string) @file_get_contents($path), true);
    if (!is_array($data)) {
        throw new RuntimeException("Cannot read the report $path");
    }

    $mutants = [];
    foreach (STATE_BY_LIST as $list => $state) {
        foreach ($data[$list] ?? [] as $entry) {
            $mutants[] = [
                'file' => (string) $entry['mutator']['originalFilePath'],
                'line' => (int) $entry['mutator']['originalStartLine'],
                'mutator' => (string) $entry['mutator']['mutatorName'],
                'diff' => normaliseDiff((string) ($entry['diff'] ?? '')),
                'change' => change((string) ($entry['diff'] ?? ''), false),
                'canonical' => change((string) ($entry['diff'] ?? ''), true),
                'state' => $state,
                'reason' => null,
            ];
        }
    }

    return $mutants;
}

/**
 * The mutants php-strain skipped, from its manifest.
 *
 * @return list<array{file: string, line: int, mutator: string, diff: string, state: string, reason: ?string}>
 */
function readSkipped(string $manifestPath): array
{
    $data = json_decode((string) @file_get_contents($manifestPath), true);
    if (!is_array($data) || !is_array($data['mutants'] ?? null)) {
        throw new RuntimeException("Cannot read the manifest $manifestPath");
    }

    $skipped = [];
    foreach ($data['mutants'] as $mutant) {
        if (($mutant['state'] ?? null) === 'unsupported') {
            $skipped[] = [
                'file' => (string) $mutant['file'],
                'line' => (int) $mutant['line'],
                'mutator' => (string) $mutant['mutator'],
                'diff' => normaliseDiff((string) $mutant['diff']),
                'change' => change((string) $mutant['diff'], false),
                'canonical' => change((string) $mutant['diff'], true),
                'state' => 'unsupported',
                'reason' => $mutant['reason'] ?? null,
            ];
        }
    }

    return $skipped;
}

/** Only the removed and added lines, each with its whitespace collapsed. */
function normaliseDiff(string $diff): string
{
    $lines = [];
    foreach (preg_split('/\R/', $diff) as $line) {
        if (str_starts_with($line, '---') || str_starts_with($line, '+++')) {
            continue;
        }
        if ($line !== '' && ($line[0] === '-' || $line[0] === '+')) {
            $lines[] = $line[0] . trim((string) preg_replace('/\s+/', ' ', substr($line, 1)));
        }
    }

    return implode("\n", $lines);
}

/**
 * What a diff changes, as code tokens without whitespace, comments and trailing commas: the code before
 * and after the mutation (context and removed lines, context and added lines) with the tokens both start
 * and end with cut off, plus those cut-off tokens of the code before (the context of the change).
 * Hunks that change no token (Infection's reprint drops blank lines) are left out.
 *
 * The tools print diffs differently: Infection a pretty-printed file with context lines, php-strain the
 * original source of the mutated node against the printed mutated node. The change itself stays the same:
 * `if ($a) {` → `if (!$a) {` and the whole statement with the same negation both change `` to `!`. The
 * context tells apart two changes that look alike, like the two `&&` of `a && b && c`.
 *
 * A pure removal or insertion next to equal code (`f(x); f(y);`) can be read at several places, so the
 * result lists each reading.
 *
 * $canonical also drops parentheses and the braces of `{$a->b}` in a string, and writes number and constant
 * string literals by their value, since a printer drops redundant parentheses, adds those braces and writes `1_000_000` as `1000000` and `"\0"` as `"\x00"`.
 *
 * @return list<array{key: string, before: list<string>, after: list<string>}>
 *         each reading: the change as text, and the context before and after it
 */
function change(string $diff, bool $canonical): array
{
    $hunks = [];
    foreach (preg_split('/^@@.*$/m', $diff) as $hunk) {
        $old = [];
        $new = [];
        foreach (preg_split('/\R/', $hunk) as $line) {
            if (str_starts_with($line, '---') || str_starts_with($line, '+++')) {
                continue;
            }
            $mark = $line === '' ? ' ' : $line[0];
            if ($mark !== '+') {
                $old[] = substr($line, 1);
            }
            if ($mark !== '-') {
                $new[] = substr($line, 1);
            }
        }
        $old = codeTokens(implode("\n", $old), $canonical);
        $new = codeTokens(implode("\n", $new), $canonical);
        if ($old !== $new) {
            $hunks[] = [$old, $new];
        }
    }
    $old = array_merge(...array_column($hunks, 0));
    $new = array_merge(...array_column($hunks, 1));

    $start = 0;
    while ($start < count($old) && $start < count($new) && $old[$start] === $new[$start]) {
        $start++;
    }
    $end = 0;
    while ($end < count($old) - $start && $end < count($new) - $start
        && $old[count($old) - 1 - $end] === $new[count($new) - 1 - $end]) {
        $end++;
    }
    $readings = [[$start, $end]];
    $longer = count($old) >= count($new) ? $old : $new;
    $length = count($longer) - $start - $end;
    if ($length > 0 && min(count($old), count($new)) - $start - $end === 0) {
        for ($at = $start; $at > 0 && $longer[$at - 1] === $longer[$at + $length - 1]; $at--) {
            $readings[] = [$at - 1, count($longer) - $at + 1 - $length];
        }
        for ($at = $start; $at + $length < count($longer) && $longer[$at] === $longer[$at + $length]; $at++) {
            $readings[] = [$at + 1, count($longer) - $at - 1 - $length];
        }
    }

    $changes = [];
    foreach ($readings as [$from, $to]) {
        $changes[] = [
            'key' => implode(' ', array_slice($old, $from, count($old) - $from - $to)) . ' → '
                . implode(' ', array_slice($new, $from, count($new) - $from - $to)),
            'before' => array_slice($old, 0, $from),
            'after' => array_slice($old, count($old) - $to),
        ];
    }

    return $changes;
}

/**
 * Whether two diffs can be the same mutant: a reading of each with the same change, in contexts of which
 * the shorter one is where the longer one meets the change (each diff shows its own amount of the
 * surrounding code). Commas are left out of the contexts, as a hunk can end at the trailing comma of a list
 * whose end it does not show.
 *
 * @param list<array{key: string, before: list<string>, after: list<string>}> $a
 * @param list<array{key: string, before: list<string>, after: list<string>}> $b
 */
function sameChange(array $a, array $b): bool
{
    $withoutCommas = static fn (array $tokens): array => array_values(array_filter($tokens, static fn (string $t): bool => $t !== ','));
    foreach ($a as $x) {
        foreach ($b as $y) {
            if ($x['key'] !== $y['key']) {
                continue;
            }
            [$xBefore, $yBefore] = [$withoutCommas($x['before']), $withoutCommas($y['before'])];
            [$xAfter, $yAfter] = [$withoutCommas($x['after']), $withoutCommas($y['after'])];
            $before = min(count($xBefore), count($yBefore));
            $after = min(count($xAfter), count($yAfter));
            if (array_slice($xBefore, count($xBefore) - $before) === array_slice($yBefore, count($yBefore) - $before)
                && array_slice($xAfter, 0, $after) === array_slice($yAfter, 0, $after)) {
                return true;
            }
        }
    }

    return false;
}

/** @return list<string> */
function codeTokens(string $code, bool $canonical): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize('<?php ' . $code),
        static fn (PhpToken $token): bool => !$token->isIgnorable(),
    ));
    $code = [];
    $braces = []; // of the open braces, innermost last: whether it is the `{` of `{$` in a string
    foreach ($tokens as $i => $token) {
        $text = $token->text;
        $interpolated = false;
        if ($text === '{' || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $braces[] = $interpolated = $token->id === T_CURLY_OPEN;
        } elseif ($text === '}') {
            $interpolated = array_pop($braces) ?? false;
        }
        if ($canonical && $interpolated) {
            continue;
        }
        if ($text === ',' && in_array($tokens[$i + 1]->text ?? null, [')', ']'], true)) {
            continue;
        }
        if ($canonical && ($text === '(' || $text === ')')) {
            continue;
        }
        if ($canonical && $token->id === T_LNUMBER) {
            $text = (string) intval(str_replace('_', '', $text), 0);
        } elseif ($canonical && $token->id === T_DNUMBER) {
            $text = var_export((float) str_replace('_', '', $text), true);
        } elseif ($canonical && $token->id === T_CONSTANT_ENCAPSED_STRING) {
            $body = substr($text, 1, -1);
            $text = var_export($text[0] === "'" ? str_replace(['\\\\', "\\'"], ['\\', "'"], $body) : stripcslashes($body), true);
        }
        $code[] = $text;
    }

    return $code;
}

/**
 * Finds the directory prefix of each side that, cut off, makes their file paths equal: for every file
 * of one side, the file of the other side with the longest common path ending votes for a pair.
 *
 * @param list<string> $left
 * @param list<string> $right
 * @return array{string, string}
 */
function commonRoots(array $left, array $right): array
{
    $votes = [];
    $rightParts = array_map(static fn (string $f): array => explode('/', $f), array_values(array_unique($right)));
    foreach (array_unique($left) as $file) {
        $parts = explode('/', $file);
        $best = 0;
        $bestPair = null;
        foreach ($rightParts as $other) {
            $common = 0;
            for ($i = 1; $i <= min(count($parts), count($other)) && $parts[count($parts) - $i] === $other[count($other) - $i]; $i++) {
                $common = $i;
            }
            if ($common > $best) {
                $best = $common;
                $bestPair = [
                    implode('/', array_slice($parts, 0, count($parts) - $common)),
                    implode('/', array_slice($other, 0, count($other) - $common)),
                ];
            }
        }
        if ($bestPair !== null) {
            $key = implode("\0", $bestPair);
            $votes[$key] = ($votes[$key] ?? 0) + 1;
        }
    }
    if ($votes === []) {
        return ['', ''];
    }
    arsort($votes);

    return explode("\0", (string) array_key_first($votes));
}

/**
 * @param list<array{file: string, line: int, mutator: string, diff: string, state: string, reason: ?string}> $mutants
 * @return array<string, list<array{file: string, line: int, mutator: string, diff: string, state: string, reason: ?string}>> by file:line:mutator
 */
function bySite(array $mutants, string $root): array
{
    $sites = [];
    foreach ($mutants as $mutant) {
        if ($root !== '' && str_starts_with($mutant['file'], $root . '/')) {
            $mutant['file'] = substr($mutant['file'], strlen($root) + 1);
        }
        $sites[$mutant['file'] . ':' . $mutant['line'] . ' ' . $mutant['mutator']][] = $mutant;
    }

    return $sites;
}

/** How the mutants of a pair were matched, from the strictest to the loosest. */
const PAIRING_STEPS = [
    'diff' => 'equal diff',
    'change' => 'the same change of tokens',
    'canonical' => 'the same change of tokens without parentheses, literals by value',
];

/**
 * Pairs the mutants of one site step by step (PAIRING_STEPS): first those whose normalised diffs are equal,
 * then those that make the same change in compatible contexts (sameChange()). A change pairs only when each
 * of the two mutants is the other's only candidate among those still unpaired. Anything else stays
 * unpaired; pairing by position could count two different mutants as one.
 *
 * @param list<array<string, mixed>> $left
 * @param list<array<string, mixed>> $right
 * @return array{list<array{array<string, mixed>, array<string, mixed>}>, list<array<string, mixed>>, list<array<string, mixed>>, array<string, int>}
 *         pairs, unpaired left, unpaired right, pairs per step
 */
function pairSite(array $left, array $right): array
{
    $pairs = [];
    $bySteps = array_fill_keys(array_keys(PAIRING_STEPS), 0);
    foreach ($left as $i => $mutant) {
        foreach ($right as $j => $other) {
            if ($mutant['diff'] === $other['diff']) {
                $pairs[] = [$mutant, $other];
                $bySteps['diff']++;
                unset($left[$i], $right[$j]);
                break;
            }
        }
    }
    foreach (['change', 'canonical'] as $step) {
        $candidates = [];
        foreach ($left as $i => $mutant) {
            foreach ($right as $j => $other) {
                if (sameChange($mutant[$step], $other[$step])) {
                    $candidates[] = [$i, $j];
                }
            }
        }
        $leftCounts = array_count_values(array_column($candidates, 0));
        $rightCounts = array_count_values(array_column($candidates, 1));
        foreach ($candidates as [$i, $j]) {
            if ($leftCounts[$i] === 1 && $rightCounts[$j] === 1) {
                $pairs[] = [$left[$i], $right[$j]];
                $bySteps[$step]++;
                unset($left[$i], $right[$j]);
            }
        }
    }

    return [$pairs, array_values($left), array_values($right), $bySteps];
}

function main(array $argv): int
{
    if (count($argv) < 3 || count($argv) > 4) {
        fwrite(STDERR, "Usage: php compare.php <infection.json> <strain.json> [<strain manifest.json>]\n");

        return 2;
    }

    try {
        $infection = readReport($argv[1]);
        $strain = readReport($argv[2]);
        $strainSkipped = isset($argv[3]) ? readSkipped($argv[3]) : [];
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 2;
    }

    $strainAll = [...$strain, ...$strainSkipped];
    [$infectionRoot, $strainRoot] = commonRoots(array_column($infection, 'file'), array_column($strainAll, 'file'));
    $left = bySite($infection, $infectionRoot);
    $right = bySite($strainAll, $strainRoot);

    $common = [];
    $onlyInfection = [];
    $onlyStrain = [];
    $bySteps = array_fill_keys(array_keys(PAIRING_STEPS), 0);
    foreach ($left + $right as $site => $_) {
        [$pairs, $restLeft, $restRight, $siteBySteps] = pairSite($left[$site] ?? [], $right[$site] ?? []);
        foreach ($siteBySteps as $step => $count) {
            $bySteps[$step] += $count;
        }
        array_push($common, ...$pairs);
        array_push($onlyInfection, ...$restLeft);
        array_push($onlyStrain, ...$restRight);
    }

    $skipped = array_values(array_filter($common, static fn (array $pair): bool => $pair[1]['state'] === 'unsupported'));
    $compared = array_values(array_filter($common, static fn (array $pair): bool => $pair[1]['state'] !== 'unsupported'));
    $differences = array_values(array_filter($compared, static fn (array $pair): bool => $pair[0]['state'] !== $pair[1]['state']));
    $agreement = $compared === [] ? 100.0 : 100 * (count($compared) - count($differences)) / count($compared);
    $generatable = count($infection) - count($skipped);
    $generated = $generatable === 0 ? 100.0 : 100 * count($compared) / $generatable;

    $out = sprintf("Mutants only in Infection: %d\n", count($onlyInfection));
    $out .= sprintf("Mutants only in php-strain: %d\n", count($onlyStrain));
    $out .= sprintf("Common mutants: %d\n", count($compared));
    foreach (PAIRING_STEPS as $step => $label) {
        $out .= sprintf("Pairs (unsupported included) by %s: %d\n", $label, $bySteps[$step]);
    }
    if ($argv[3] ?? null) {
        $out .= sprintf("Infection's mutants php-strain skipped as unsupported: %d\n", count($skipped));
        $out .= sprintf("Generated by php-strain: %.2f%% of Infection's mutants that are not unsupported\n", $generated);
    }
    $out .= sprintf("State agreement on common mutants: %.2f%% (%d of %d)\n", $agreement, count($compared) - count($differences), count($compared));

    $lines = [];
    foreach ($differences as [$a, $b]) {
        $lines[] = sprintf('%s:%d %s %s→%s', $a['file'], $a['line'], $a['mutator'], $a['state'], $b['state']);
    }
    foreach ($onlyInfection as $a) {
        $lines[] = sprintf('%s:%d %s %s→none', $a['file'], $a['line'], $a['mutator'], $a['state']);
    }
    foreach ($onlyStrain as $b) {
        $lines[] = sprintf('%s:%d %s none→%s', $b['file'], $b['line'], $b['mutator'], $b['state']);
    }
    sort($lines);
    $out .= "Differences:\n";
    foreach ($lines as $line) {
        $out .= "  $line\n";
    }

    echo $out;

    return 0;
}

exit(main($argv));
