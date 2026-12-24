<?php

declare(strict_types=1);

// The auto_prepend_file of a fallback run (see FallbackCommand), loaded by every PHP process of the run before
// anything of the project: PHPUnit's own and each child PHPUnit starts for an isolated test. With the job the
// environment variable STRAIN_FALLBACK_JOB names, it makes PHP load the job's variant of the compiled sources and sets
// the active mutant (in mutate mode arming the job's alarm), then creates <outDir>/started.<tag>; at the end of the
// process, in record mode, it writes the mutants (N) and probes (-P) the process reached to <outDir>/hits.<tag>.json.
// The tag is the PID of the process that writes the file and 8 random hex digits: a PID the system gives again to a
// later child of the run must not replace a file of an earlier one, nor a process a test forks (it inherits the
// shutdown function) a file of its parent. What keeps it from doing that (an unreadable job or map, opcache on for the
// CLI, a source loaded past it) is written to <outDir>/error.<tag> when the job names outDir, and to stderr; a process
// it cannot set up ends with exit code 2 before the project runs. Then it requires the auto_prepend_file the job
// recorded, which the tool's replaced. Without the variable (or with it empty) it does nothing at all: any PHP process
// inheriting the ini directory loads it. Like the worker, it loads only the runtime, by path, never an autoloader of
// the tool.

if ((string) getenv('STRAIN_FALLBACK_JOB') !== '') {
    // Required in the global scope, as PHP runs an auto_prepend_file; with none recorded, this file, which
    // require_once skips as it is already included. No variable is left behind in the project's global scope.
    require_once (static function (): string {
        // The random part is drawn once; the PID is read whenever a file is named, as a process a test forks inherits
        // the shutdown function below and must not replace the files of the process it was forked from.
        try {
            $random = bin2hex(random_bytes(4));
        } catch (\Throwable) {
            // No source of randomness: one that is not cryptographic still keeps a reused PID apart.
            $random = sprintf('%08x', crc32(uniqid((string) getmypid(), true)));
        }
        $tag = static fn (): string => getmypid() . '.' . $random;
        $fail = static function (string $message, ?string $outDir) use ($tag): never {
            if ($outDir !== null) {
                @file_put_contents($outDir . '/error.' . $tag(), $message);
            }
            fwrite(STDERR, "php-strain fallback run: $message\n");
            exit(2);
        };

        require_once __DIR__ . '/autoload.php';

        // The ini directory turns it off; a -d setting given to a process of the run could still turn it on.
        $opcache = \Strain\Runtime\RecordRun::opcacheEnabledForCli();

        try {
            $job = \Strain\Runtime\FallbackJob::fromFile((string) getenv('STRAIN_FALLBACK_JOB'));
        } catch (\RuntimeException $e) {
            $fail($e->getMessage(), null);
        }

        if ($opcache) {
            $fail(
                'opcache is enabled for the CLI and could serve the original sources; run with -d opcache.enable_cli=0.',
                $job->outDir,
            );
        }

        $json = @file_get_contents($job->mapFile);
        $manifest = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($manifest['files'] ?? null)) {
            $fail("Cannot read the map of the compiled sources {$job->mapFile}.", $job->outDir);
        }
        // As the worker builds it: PHP resolves include paths before calling the stream wrapper.
        $map = [];
        foreach ($manifest['files'] as $source => $variants) {
            if (!is_array($variants) || !is_string($variants[$job->mode] ?? null)) {
                $fail("Malformed entry for $source in {$job->mapFile}.", $job->outDir);
            }
            $real = realpath((string) $source);
            if ($real !== false) {
                $map[$real] = $variants[$job->mode];
            }
        }
        \Strain\Runtime\SourceInterceptor::enable($map);
        \Strain\Runtime\M::$id = $job->mutant;
        // A run whose worker is gone still ends: PHPUnit's process and each child it starts, by its own alarm. The
        // worker kills the run at its deadline, before any of them (see FallbackRunner::start()).
        if ($job->mode === 'mutate' && $job->alarm > 0 && function_exists('pcntl_alarm')) {
            pcntl_alarm($job->alarm);
        }

        register_shutdown_function(static function () use ($job, $tag): void {
            $bypassed = \Strain\Runtime\SourceInterceptor::bypassed();
            if ($bypassed !== []) {
                @file_put_contents($job->outDir . '/error.' . $tag(), \Strain\Runtime\SourceInterceptor::bypassMessage($bypassed));
            }
            if ($job->mode === 'record') {
                $file = $job->outDir . '/hits.' . $tag() . '.json';
                // What the record variant wrote into M::$r: mutant N as N, probe P as -P.
                $taken = \Strain\Runtime\M::take();
                $json = json_encode([...$taken['hits'], ...array_map(static fn (int $probe): int => -$probe, $taken['probes'])]);
                // Renamed into place, so a hit file is complete or missing.
                if (@file_put_contents($file . '.tmp', $json) !== strlen((string) $json) || !@rename($file . '.tmp', $file)) {
                    @file_put_contents($job->outDir . '/error.' . $tag(), "Cannot write $file.");
                }
            }
        });

        $marker = $job->outDir . '/started.' . $tag();
        if (!@touch($marker)) {
            $fail("Cannot write the marker $marker.", $job->outDir);
        }

        return $job->prependFile !== '' ? $job->prependFile : __FILE__;
    })();
}
