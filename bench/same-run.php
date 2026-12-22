<?php

declare(strict_types=1);

// Usage: php bench/same-run.php <dirA> <dirB> [--ignore=id,id,…]
//
// Compares two php-strain runs, each a directory with the run's manifest.json, recording.json and
// results.json (<tmp dir>/cache of a run). Prints how many differ, and the ids of at most 20 of each:
//   - tests whose recorded points differ (as sets), and points reached outside tests in one run only;
//   - the plan (MutationPlan::build over each run's own files, not precise and precise): per mutant
//     the state decided up front, or the set of tests selected for it; durations and order do not count;
//   - the mutants' states in results.json.
// Probes are compared only through the plan: a probe no mutant's plan depends on may be missing.
// Ignored mutants are left out of everything, as points of tests too.
// Exit codes: 0 identical, 1 different, 2 a file is missing or unreadable, or bad usage.

require dirname(__DIR__) . '/vendor/autoload.php';

use Strain\Runtime\MutationPlan;

ini_set('memory_limit', '-1');

$positional = [];
$ignore = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--ignore=')) {
        foreach (array_filter(explode(',', substr($arg, 9)), static fn (string $id): bool => $id !== '') as $id) {
            $ignore[(int) $id] = true;
        }
    } else {
        $positional[] = $arg;
    }
}
if (count($positional) !== 2 || str_starts_with($positional[0], '--') || str_starts_with($positional[1], '--')) {
    fwrite(STDERR, "Usage: php bench/same-run.php <dirA> <dirB> [--ignore=id,id,…]\n");
    exit(2);
}

/** @return array{manifest: array<string, mixed>, recording: array<string, mixed>, results: array<string, string>} */
$load = static function (string $dir): array {
    $run = [];
    foreach (['manifest', 'recording', 'results'] as $name) {
        $file = rtrim($dir, '/') . "/$name.json";
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($data)) {
            fwrite(STDERR, "Cannot read $file.\n");
            exit(2);
        }
        $run[$name] = $data;
    }

    return $run;
};
$a = $load($positional[0]);
$b = $load($positional[1]);

$lines = [];
$differ = false;
/** @param list<string> $items */
$section = static function (string $title, array $items) use (&$lines, &$differ): void {
    $lines[] = "$title: " . count($items);
    foreach (array_slice($items, 0, 20) as $item) {
        $lines[] = "  $item";
    }
    if (count($items) > 20) {
        $lines[] = '  … and ' . (count($items) - 20) . ' more';
    }
    $differ = $differ || $items !== [];
};
/** @param list<int|string> $ids */
$clean = static function (array $ids) use ($ignore): array {
    $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => !isset($ignore[$id])));
    sort($ids);

    return $ids;
};

if ($ignore !== []) {
    $ids = array_keys($ignore);
    sort($ids);
    $lines[] = 'Ignored mutants: ' . implode(', ', $ids);
}

// (a) Points per test, and points outside tests.
$testsA = $a['recording']['tests'] ?? [];
$testsB = $b['recording']['tests'] ?? [];
$tests = array_keys($testsA + $testsB);
sort($tests);
$pointDiffs = [];
foreach ($tests as $test) {
    $pa = isset($testsA[$test]) ? $clean($testsA[$test]['points'] ?? []) : null;
    $pb = isset($testsB[$test]) ? $clean($testsB[$test]['points'] ?? []) : null;
    if ($pa !== $pb) {
        $pointDiffs[] = $pa === null ? "$test (only in B)" : ($pb === null ? "$test (only in A)" : (string) $test);
    }
}
$section('Tests with different points', $pointDiffs);
$outA = $clean($a['recording']['outsidePoints'] ?? []);
$outB = $clean($b['recording']['outsidePoints'] ?? []);
$outside = [];
foreach (array_diff($outA, $outB) as $id) {
    $outside[$id] = "$id (only in A)";
}
foreach (array_diff($outB, $outA) as $id) {
    $outside[$id] = "$id (only in B)";
}
ksort($outside);
$section('Points outside tests in one run only', array_values($outside));

// (b) The plan, per mutant: a decided state, or the set of tests to run.
/** @return array<int, string> */
$plan = static function (array $run, bool $precise) use ($ignore): array {
    $built = MutationPlan::build($run['manifest']['mutants'] ?? [], $run['recording'], $precise, 10.0);
    $byMutant = [];
    foreach ($built['decided'] as $id => $state) {
        $byMutant[(int) $id] = $state;
    }
    foreach ($built['toRun'] as $mutant) {
        $tests = [];
        foreach ($mutant['classes'] as $group) {
            array_push($tests, ...$group['tests']);
        }
        sort($tests);
        $byMutant[(int) $mutant['id']] = 'run ' . implode(' ', $tests);
    }

    return array_diff_key($byMutant, $ignore);
};
$describe = static fn (?string $entry): string => $entry === null ? 'none' : (str_starts_with($entry, 'run ') ? 'run' : $entry);
foreach ([false => 'not precise', true => 'precise'] as $precise => $label) {
    $planA = $plan($a, (bool) $precise);
    $planB = $plan($b, (bool) $precise);
    $ids = array_keys($planA + $planB);
    sort($ids);
    $diffs = [];
    foreach ($ids as $id) {
        $ea = $planA[$id] ?? null;
        $eb = $planB[$id] ?? null;
        if ($ea !== $eb) {
            $da = $describe($ea);
            $db = $describe($eb);
            $diffs[] = $da === 'run' && $db === 'run' ? "$id other tests" : "{$id} {$da}→{$db}";
        }
    }
    $section("Plan ($label), mutants that differ", $diffs);
}

// (c) States.
$statesA = array_diff_key($a['results'], $ignore);
$statesB = array_diff_key($b['results'], $ignore);
$ids = array_map('intval', array_keys($statesA + $statesB));
sort($ids);
$stateDiffs = [];
foreach ($ids as $id) {
    $sa = $statesA[$id] ?? 'none';
    $sb = $statesB[$id] ?? 'none';
    if ($sa !== $sb) {
        $stateDiffs[] = "{$id} {$sa}→{$sb}";
    }
}
$section('Mutant states that differ', $stateDiffs);

$lines[] = $differ ? 'Different.' : 'Identical.';
echo implode("\n", $lines), "\n";
exit($differ ? 1 : 0);
