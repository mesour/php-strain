<?php

declare(strict_types=1);

// Usage: php bench/public/config.php <library dir>
//
// Writes <library dir>/strain-bench.json5, the configuration both tools run with, from the library's own Infection
// configuration, and prints the name of that file, or "none" (then: src and the default mutators). Only the keys that
// say what is mutated and tested are kept. Left out are the logs, the threads, the minimum scores (a missed one is
// exit code 1), staticAnalysisTool (Infection would kill mutants php-strain cannot) and timeout (both tools use the
// default of 10 s; one library sets 1000 s, which every endless loop would take).
// Exit code 2: the configuration cannot be read or the file cannot be written.

require __DIR__ . '/../../vendor/autoload.php';

use ColinODell\Json5\Json5Decoder;

const NAMES = ['infection.json5', 'infection.json5.dist', 'infection.json', 'infection.json.dist'];
const KEPT = ['source', 'mutators', 'phpUnit', 'bootstrap', 'testFramework'];

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(2);
}

$dir = rtrim($argv[1] ?? '', '/');
if ($dir === '' || !is_dir($dir)) {
    fail('Usage: php bench/public/config.php <library dir>');
}

$from = 'none';
// Objects, not arrays: an empty object must not come out as an empty list.
$own = (object) ['source' => (object) ['directories' => ['src']], 'mutators' => (object) ['@default' => true]];
foreach (NAMES as $name) {
    if (is_file("$dir/$name")) {
        $from = $name;
        try {
            $own = Json5Decoder::decode((string) file_get_contents("$dir/$name"), false);
        } catch (Throwable $e) {
            fail("Invalid configuration $dir/$name: " . $e->getMessage());
        }
        if (!$own instanceof stdClass) {
            fail("Invalid configuration $dir/$name: expected an object");
        }
        break;
    }
}

$derived = new stdClass();
foreach (KEPT as $key) {
    if (property_exists($own, $key)) {
        $derived->{$key} = $own->{$key};
    }
}
$derived->tmpDir = '/work/infection';

$json = json_encode($derived, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
if (@file_put_contents("$dir/strain-bench.json5", $json) !== strlen($json)) {
    fail("Cannot write $dir/strain-bench.json5");
}
echo $from, "\n";
