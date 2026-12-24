<?php

declare(strict_types=1);

// Usage: php bench/fallback-plan.php <dir>...
//
// From a run's manifest.json, recording.json and results.json (as fallback-run.sh copies them): the fallback runs its
// plan implies. Per directory: tests and test classes of the recording, the mutants with fallback classes, classes
// and tests per such mutant, and bounds on the PHPUnit processes of the mutation phase (an escaped mutant runs all
// its classes, any other at least the first), with the recorded time of all their classes and of the first of each.
// Built by MutationPlan::build with the default timeout of 10 s, not precise.

require dirname(__DIR__) . '/vendor/autoload.php';

use Strain\Runtime\MutationPlan;

if ($argc < 2) {
    fwrite(STDERR, "Usage: php bench/fallback-plan.php <dir>...\n");
    exit(2);
}
foreach (array_slice($argv, 1) as $dir) {
    [$manifest, $recording, $results] = array_map(
        static fn (string $name): array => json_decode((string) file_get_contents("$dir/$name.json"), true, 512, JSON_THROW_ON_ERROR),
        ['manifest', 'recording', 'results'],
    );
    $plan = MutationPlan::build($manifest['mutants'], $recording, false, 10.0);
    $mutants = 0;
    $classes = 0;
    $tests = 0;
    $low = 0;
    $recorded = 0.0;
    $recordedFirst = 0.0;
    foreach ($plan['toRun'] as $entry) {
        $count = count($entry['fallback']);
        if ($count === 0) {
            continue;
        }
        $mutants++;
        $classes += $count;
        $low += $results[$entry['id']] === 'escaped' ? $count : 1;
        foreach ($entry['fallback'] as $class) {
            $tests += count($class['tests']);
        }
        $recorded += array_sum($entry['fallbackRecorded']);
        $recordedFirst += $entry['fallbackRecorded'][0];
    }
    $testClasses = count(array_unique(array_map(static fn (string $id): string => explode('::', $id)[0], array_map('strval', array_keys($recording['tests'])))));
    printf(
        "%s: %d tests in %d classes; %d mutants with fallback classes, %.2f classes and %.2f tests each; PHPUnit processes"
            . " in the mutation phase between %d and %d; recorded time of all their classes %.1f s, of the first of each %.1f s\n",
        basename($dir), count($recording['tests']), $testClasses, $mutants, $classes / max(1, $mutants), $tests / max(1, $mutants),
        $low, $classes, $recorded, $recordedFirst,
    );
}
