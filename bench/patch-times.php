<?php

declare(strict_types=1);

// Usage: php bench/patch-times.php <recording.json> <times from recording.json>
//
// Replaces every test's `ms` and every class's `overheadMs` in the first recording by the values of
// the second, matched by key, and writes the first file back. With the times of an earlier run the
// mutants get that run's time limits, so a mutate step on the patched recording can be compared
// state by state with the earlier run (bench/same-run.php) without mutants at the edge of their limit
// changing state. Prints how many were replaced and every key found on one side only.
// Exit code 0: every key matched, 1: some key is on one side only (the rest is still replaced), 2: bad input.

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php bench/patch-times.php <recording.json> <times from recording.json>\n");
    exit(2);
}
$read = static function (string $file): array {
    $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($data) || !is_array($data['tests'] ?? null) || !is_array($data['classes'] ?? null)) {
        fwrite(STDERR, "Cannot read $file as a recording.\n");
        exit(2);
    }

    return $data;
};
$target = $read($argv[1]);
$source = $read($argv[2]);

$missing = 0;
foreach (['tests' => 'ms', 'classes' => 'overheadMs'] as $section => $field) {
    $replaced = 0;
    foreach ($target[$section] as $key => $entry) {
        if (!isset($source[$section][$key][$field])) {
            echo "$section: $key only in {$argv[1]}\n";
            $missing++;
            continue;
        }
        $target[$section][$key][$field] = $source[$section][$key][$field];
        $replaced++;
    }
    foreach (array_diff_key($source[$section], $target[$section]) as $key => $_) {
        echo "$section: $key only in {$argv[2]}\n";
        $missing++;
    }
    echo "$section: $replaced $field replaced\n";
}

$json = json_encode($target, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
if (file_put_contents($argv[1], $json) !== strlen($json)) {
    fwrite(STDERR, "Cannot write {$argv[1]}.\n");
    exit(2);
}
exit($missing === 0 ? 0 : 1);
