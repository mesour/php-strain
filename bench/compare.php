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
// mutator and its normalised diff (the removed and added lines, whitespace collapsed). Mutants of one
// mutator on one line whose diffs do not match exactly are paired in report order. See bench/README.md.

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

/**
 * Pairs the mutants of one site: equal diffs first, then the rest in report order.
 *
 * @param list<array<string, mixed>> $left
 * @param list<array<string, mixed>> $right
 * @return array{list<array{array<string, mixed>, array<string, mixed>}>, list<array<string, mixed>>, list<array<string, mixed>>}
 */
function pairSite(array $left, array $right): array
{
    $pairs = [];
    foreach ($left as $i => $mutant) {
        foreach ($right as $j => $other) {
            if ($mutant['diff'] === $other['diff']) {
                $pairs[] = [$mutant, $other];
                unset($left[$i], $right[$j]);
                break;
            }
        }
    }
    $left = array_values($left);
    $right = array_values($right);
    $paired = min(count($left), count($right));
    for ($i = 0; $i < $paired; $i++) {
        $pairs[] = [$left[$i], $right[$i]];
    }

    return [$pairs, array_slice($left, $paired), array_slice($right, $paired)];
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
    foreach ($left + $right as $site => $_) {
        [$pairs, $restLeft, $restRight] = pairSite($left[$site] ?? [], $right[$site] ?? []);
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
