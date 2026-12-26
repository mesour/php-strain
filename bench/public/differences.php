<?php

declare(strict_types=1);

// Usage: php bench/public/differences.php <compare.txt> [<second compare.txt>]
//        php bench/public/differences.php --files <compare.txt>
//
// Prints the differences of a comparison (the output of bench/compare.php) as a TSV. With the comparison of a second
// run, "repeat" says whether a mutant with a state in both tools differed the same way again: stable or changed. It is
// "-" for a mutant of one tool only, and without a second run. Equal lines are counted one by one.
// --files prints the files of the mutants with two different states, joined by commas: what a second run has to cover.
// Exit code 2: a file is not a complete comparison.

/** @return list<string> */
function differenceLines(string $path): array
{
    $parts = explode("\nDifferences:\n", "\n" . @file_get_contents($path), 2);
    if (count($parts) !== 2) {
        fwrite(STDERR, "$path is not a complete comparison\n");
        exit(2);
    }

    return array_values(array_filter(array_map('trim', explode("\n", $parts[1])), static fn (string $line): bool => $line !== ''));
}

/** @return array{string, string, string, string, string} file, line, mutator, Infection's state, php-strain's state */
function fields(string $line): array
{
    if (preg_match('/^(.+):(\d+) (\S+) (\S+)→(\S+)$/u', $line, $m) !== 1) {
        fwrite(STDERR, "Not a difference: $line\n");
        exit(2);
    }

    return [$m[1], $m[2], $m[3], $m[4], $m[5]];
}

$args = array_slice($argv, 1);
$filesOnly = ($args[0] ?? null) === '--files';
if ($filesOnly) {
    array_shift($args);
}
if ($args === [] || count($args) > ($filesOnly ? 1 : 2)) {
    fwrite(STDERR, "Usage: php bench/public/differences.php [--files] <compare.txt> [<second compare.txt>]\n");
    exit(2);
}

$lines = differenceLines($args[0]);
$again = isset($args[1]) ? array_count_values(differenceLines($args[1])) : null;

$files = [];
$out = "file\tline\tmutator\tinfection\tstrain\trepeat\n";
foreach ($lines as $line) {
    $fields = fields($line);
    $repeat = '-';
    if ($fields[3] !== 'none' && $fields[4] !== 'none') {
        $files[$fields[0]] = true;
        if ($again !== null) {
            $repeat = ($again[$line] ?? 0) > 0 ? 'stable' : 'changed';
            $again[$line] = ($again[$line] ?? 0) - 1;
        }
    }
    $out .= implode("\t", [...$fields, $repeat]) . "\n";
}
echo $filesOnly ? implode(',', array_keys($files)) . "\n" : $out;
