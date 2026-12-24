<?php

declare(strict_types=1);

// Usage: php fallback-worker.php <job JSON> <jobFile> <workDir> <major> [<random seed>]
// Stands in for the worker that starts fallback runs (tests/Runtime/FallbackRunTest.php): in a PHP process of its own,
// started with the settings a test chooses, it builds the job from the JSON (the constructor's arguments by name, so
// the job records this process's auto_prepend_file), writes it to <jobFile>, prepares the ini directory in <workDir>
// and prints {"prependFile": ..., "command": FallbackCommand::for(...)} as JSON. Like the worker, it loads only the
// runtime, by path.

use Strain\Runtime\FallbackCommand;
use Strain\Runtime\FallbackJob;

require dirname(__DIR__, 2) . '/src/Runtime/autoload.php';

[, $spec, $jobFile, $workDir, $major] = $argv;
$seed = isset($argv[5]) ? (int) $argv[5] : null;
$job = new FallbackJob(...json_decode($spec, true, flags: JSON_THROW_ON_ERROR));
$job->toFile($jobFile);
$iniDir = FallbackCommand::prepareIniDir($workDir);

echo json_encode(
    ['prependFile' => $job->prependFile, 'command' => FallbackCommand::for($job, $jobFile, $iniDir, (int) $major, $seed)],
    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
);
