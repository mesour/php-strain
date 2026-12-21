<?php

declare(strict_types=1);

// Usage: php bench/phases.php <infection.json5> <threads> <tmp dir>
//
// Runs php-strain's three steps the way `strain` does (compile, record, mutate) and prints how long
// each took. In the mutate step the time to the first result is the warm-up run plus building fresh
// tests plus the first mutant; the rest is forking and running the covering tests in the children.
// Also prints the summed duration of the covering tests of the mutants that ran, as recorded, which
// is what the children spend in tests when nothing is cut short by a first failure.

require dirname(__DIR__) . '/vendor/autoload.php';

use Strain\Config\InfectionConfig;
use Strain\Runtime\MutationPlan;

if ($argc !== 4) {
    fwrite(STDERR, "Usage: php bench/phases.php <infection.json5> <threads> <tmp dir>\n");
    exit(2);
}
[, $configFile, $threads, $tmpDir] = $argv;

$config = InfectionConfig::load((string) getcwd(), str_starts_with($configFile, '/') ? $configFile : getcwd() . '/' . $configFile);
$cacheDir = rtrim($tmpDir, '/') . '/cache';
@mkdir($cacheDir, 0777, true);
file_put_contents("$tmpDir/sources.txt", implode("\n", $config->sourceFiles) . "\n");
file_put_contents("$tmpDir/settings.json", json_encode($config->mutators, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
$bin = dirname(__DIR__) . '/bin';

/**
 * Runs a PHP script like RunCommand does and returns [seconds, seconds to the first byte on stderr].
 *
 * @param list<string> $command
 * @return array{float, ?float}
 */
$run = static function (array $command): array {
    $start = hrtime(true);
    $process = proc_open([PHP_BINARY, '-d', 'opcache.enable_cli=0', ...$command], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
    $first = null;
    $stderr = '';
    while (($chunk = fread($pipes[2], 8192)) !== false && ($chunk !== '' || !feof($pipes[2]))) {
        if ($chunk !== '' && $first === null) {
            $first = (hrtime(true) - $start) / 1e9;
        }
        $stderr .= $chunk;
    }
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0) {
        fwrite(STDERR, 'Step failed with exit code ' . $code . ': ' . implode(' ', $command) . "\n" . substr($stderr, -4000));
        exit(2);
    }

    return [(hrtime(true) - $start) / 1e9, $first];
};

$common = [$config->projectDir, $config->phpunitXml, $cacheDir];
[$compile] = $run([$bin . '/strain-compile', $cacheDir, "$tmpDir/sources.txt", "$tmpDir/settings.json"]);
[$record] = $run([$bin . '/strain-worker', 'record', ...$common]);
[$mutate, $firstResult] = $run([$bin . '/strain-worker', 'mutate', ...$common, '--jobs=' . $threads, '--timeout=' . $config->timeout]);

$manifest = json_decode((string) file_get_contents("$cacheDir/manifest.json"), true);
$recording = json_decode((string) file_get_contents("$cacheDir/recording.json"), true);
$plan = MutationPlan::build($manifest['mutants'], $recording, false, $config->timeout);
$suiteMs = array_sum(array_column($recording['tests'], 'ms'));
$testMs = 0.0;
foreach ($plan['toRun'] as $mutant) {
    foreach ($mutant['classes'] as $group) {
        foreach ($group['tests'] as $test) {
            $testMs += $recording['tests'][$test]['ms'];
        }
    }
}

printf("compile: %.2f s (%d files, %d mutants)\n", $compile, count($manifest['files']), count($manifest['mutants']));
printf("record: %.2f s (%d tests, %.2f s in tests)\n", $record, count($recording['tests']), $suiteMs / 1000);
printf("mutate: %.2f s with %s jobs (%d mutants run)\n", $mutate, $threads, count($plan['toRun']));
printf("  to the first result (warm-up, rebuild, first mutant): %.2f s\n", $firstResult ?? 0.0);
printf("  forks and tests after it: %.2f s (covering tests as recorded: %.2f s in total)\n", $mutate - ($firstResult ?? 0.0), $testMs / 1000);
printf("total: %.2f s\n", $compile + $record + $mutate);
