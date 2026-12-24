<?php

declare(strict_types=1);

// Usage: php bench/same-states.php <dirA> <dirB>...
//
// Compares the mutant states in results.json of each <dirB> with those of <dirA> (directories as fallback-run.sh
// writes them, or any with a results.json; <dirA> also needs manifest.json), printing the count of each state per
// directory and every mutant whose state differs, as `id file:line mutator stateA -> stateB`. Unlike same-run.php it
// compares only states, for runs whose points and plans differ by design (a fallback run against the shared run).
// Exit code 0: every state equal, 1: a difference, 2: a file is missing.

if ($argc < 3) {
    fwrite(STDERR, "Usage: php bench/same-states.php <dirA> <dirB>...\n");
    exit(2);
}
$read = static function (string $file): array {
    $json = @file_get_contents($file);
    if ($json === false) {
        fwrite(STDERR, "Missing: $file\n");
        exit(2);
    }

    return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
};
$dirs = array_slice($argv, 1);
$results = array_map(static fn (string $dir): array => $read("$dir/results.json"), $dirs);
$info = [];
foreach ($read("$dirs[0]/manifest.json")['mutants'] as $mutant) {
    $info[(string) $mutant['id']] = $mutant;
}
foreach ($dirs as $i => $dir) {
    $counts = array_count_values($results[$i]);
    ksort($counts);
    $parts = [];
    foreach ($counts as $state => $count) {
        $parts[] = "$state $count";
    }
    printf("%s: %d mutants (%s)\n", basename($dir), count($results[$i]), implode(', ', $parts));
}
$differ = 0;
foreach (array_slice($dirs, 1, null, true) as $i => $dir) {
    $ids = array_unique([...array_map('strval', array_keys($results[0])), ...array_map('strval', array_keys($results[$i]))]);
    sort($ids, SORT_NUMERIC);
    $lines = [];
    foreach ($ids as $id) {
        $a = $results[0][$id] ?? 'none';
        $b = $results[$i][$id] ?? 'none';
        if ($a !== $b) {
            $m = $info[$id] ?? [];
            $lines[] = sprintf('  %s %s:%s %s %s -> %s', $id, $m['file'] ?? '?', $m['line'] ?? '?', $m['mutator'] ?? '?', $a, $b);
        }
    }
    printf("%s vs %s: %d of %d differ\n", basename($dirs[0]), basename($dir), count($lines), count($ids));
    foreach ($lines as $line) {
        echo $line, "\n";
    }
    $differ += count($lines);
}
exit($differ === 0 ? 0 : 1);
