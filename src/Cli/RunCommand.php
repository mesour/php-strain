<?php

declare(strict_types=1);

namespace Strain\Cli;

use InvalidArgumentException;
use Strain\Config\InfectionConfig;
use Strain\Report\ConsoleReport;
use Strain\Report\InfectionJsonReport;
use Strain\Report\Scores;
use Strain\Runtime\FallbackCommand;
use Strain\Runtime\FallbackTests;
use Strain\Runtime\MutationPlan;
use Strain\Runtime\RecordRun;

/**
 * `strain`: reads the Infection configuration, runs compile, record and mutate as subprocesses and reports. The tests
 * the recording put in the fallback run, and those it excluded, are counted by reason before the mutation phase; after
 * it, <work dir>/fallback.json names them, those the mutation phase moved there included, and the mutants a fallback
 * run decided, which the summary counts.
 * Exit codes: 0 ok, 1 score below the minimum (or --check-warm found differences),
 * 2 baseline tests failed or an engine step failed, 3 missing extension or invalid configuration/usage.
 */
final class RunCommand
{
    private const VALUE_OPTIONS = ['configuration', 'threads', 'min-msi', 'min-covered-msi', 'filter', 'tmp-dir', 'log-json', 'fallback-record'];
    private const FLAG_OPTIONS = ['show-mutations', 'no-progress', 'precise', 'no-warm', 'check-warm', 'fallback-all', 'show-fallback'];

    /**
     * The descriptor the mutate worker reports on (--report-fd): not 3, which a test's own code may take for its own,
     * but the highest number the /bin/sh before every fallback run's PHPUnit can close (dash names descriptors 0 to 9
     * only), so that it never reaches a PHPUnit process (see FallbackRunner).
     */
    public const REPORT_FD = 9;

    /** Above this many tests a recording of every test, one PHPUnit process each, gets the hint of --fallback-record=class. */
    private const FALLBACK_HINT_TESTS = 200;

    /** Of a worker that ended without a message of its own, at most this many of the last lines of its output are shown. */
    private const OUTPUT_TAIL_LINES = 20;

    /** … and at most this many bytes of them. */
    private const OUTPUT_TAIL_BYTES = 4000;

    /** @var callable(string, bool): void */
    private $write;

    /**
     * @param list<string>|null $loadedExtensions names of the loaded PHP extensions, null = this process's
     * @param (callable(string, bool): void)|null $write receives the text and whether it is an error message, null = stdout/stderr
     * @param string|null $workingDir where the default configuration file is looked for, null = the current directory
     * @param string|null $autoloader the Composer autoloader that knows this tool's classes (bin/strain passes the one it
     *                                loaded), handed to the compile step, which needs them too; null = the compile step
     *                                looks for one itself
     */
    public function __construct(
        private readonly ?array $loadedExtensions = null,
        ?callable $write = null,
        private readonly ?string $workingDir = null,
        private readonly ?string $autoloader = null,
    ) {
        $this->write = $write ?? static function (string $text, bool $error): void {
            fwrite($error ? STDERR : STDOUT, $text);
        };
    }

    /**
     * @param list<string> $args command line arguments without the script name
     */
    public function run(array $args): int
    {
        try {
            [$options, $flags, $patterns] = $this->parseArguments($args);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage() . "\n" . $this->usage(), 3);
        }
        if (isset($flags['check-warm'], $flags['no-warm'])) {
            return $this->fail("--check-warm compares a warm and a cold run, so it cannot be combined with --no-warm\n" . $this->usage(), 3);
        }
        $granularity = $options['fallback-record'] ?? 'test';
        if (!in_array($granularity, ['test', 'class'], true)) {
            return $this->fail("--fallback-record must be \"test\" or \"class\"\n" . $this->usage(), 3);
        }
        foreach ($patterns as $pattern) {
            $problem = FallbackTests::invalidPattern($pattern);
            if ($problem !== null) {
                return $this->fail("$problem\n", 3);
            }
        }

        $missing = RecordRun::missingExtensions($this->loadedExtensions ?? get_loaded_extensions());
        if ($missing !== []) {
            return $this->fail(
                'Missing PHP extension(s): ' . implode(', ', $missing)
                . "\nInstall them, e.g. in Docker: docker-php-ext-install " . implode(' ', $missing) . "\n",
                3,
            );
        }

        try {
            $cwd = $this->workingDir ?? (string) getcwd();
            $explicit = $options['configuration'] ?? null;
            if ($explicit !== null && !str_starts_with($explicit, '/')) {
                $explicit = $cwd . '/' . $explicit;
            }
            $config = InfectionConfig::load($cwd, $explicit);
            $threads = $this->threads($options['threads'] ?? $config->threads);
            $minMsi = $this->percentage($options, 'min-msi', $config->minMsi);
            $minCoveredMsi = $this->percentage($options, 'min-covered-msi', $config->minCoveredMsi);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage() . "\n", 3);
        }
        foreach ($config->warnings as $warning) {
            ($this->write)("Warning: $warning\n", true);
        }
        if (!is_file($config->phpunitXml)) {
            return $this->fail("PHPUnit configuration not found: {$config->phpunitXml}\n", 3);
        }
        // The workers load the project's classes and PHPUnit from there and from nowhere else.
        if (!is_file($config->projectDir . '/vendor/autoload.php')) {
            return $this->fail(RecordRun::autoloaderMissingMessage($config->projectDir) . "\n", 3);
        }

        $sources = $config->sourceFiles;
        if (isset($options['filter'])) {
            $needles = array_filter(array_map('trim', explode(',', $options['filter'])), static fn (string $n): bool => $n !== '');
            $sources = array_values(array_filter($sources, static function (string $file) use ($needles): bool {
                foreach ($needles as $needle) {
                    if (str_contains($file, $needle)) {
                        return true;
                    }
                }

                return false;
            }));
        }
        if ($sources === []) {
            return $this->fail("No source files to mutate.\n", 3);
        }

        $tmpDir = rtrim($options['tmp-dir'] ?? $config->tmpDir, '/');
        $cacheDir = $tmpDir . '/cache';
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0777, true) && !is_dir($cacheDir)) {
            return $this->fail("Cannot create the directory $cacheDir\n", 3);
        }
        // Nothing of an earlier run may be taken for this run's.
        foreach (["$cacheDir/manifest.json", "$cacheDir/recording.json", "$cacheDir/results.json", "$cacheDir/fallback-mutants.json", "$cacheDir/cold-mutants.json", "$tmpDir/fallback.json"] as $stale) {
            if (!@unlink($stale) && file_exists($stale)) {
                return $this->fail("Cannot remove $stale of an earlier run\n", 3);
            }
        }
        $inputs = [
            $tmpDir . '/sources.txt' => implode("\n", $sources) . "\n",
            $tmpDir . '/settings.json' => json_encode($config->mutators, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT),
        ];
        foreach ($inputs as $file => $content) {
            if (@file_put_contents($file, $content) !== strlen($content)) {
                return $this->fail("Cannot write $file\n", 3);
            }
        }

        $bin = dirname(__DIR__, 2) . '/bin';
        $compile = [$bin . '/strain-compile', ...($this->autoloader !== null ? ['--autoload=' . $this->autoloader] : [])];
        [$code] = $this->exec([...$compile, $cacheDir, $tmpDir . '/sources.txt', $tmpDir . '/settings.json'], false);
        if ($code !== 0) {
            return $this->fail("Compilation failed.\n", 2);
        }
        $manifest = $this->readJson($cacheDir . '/manifest.json');
        if ($manifest === null) {
            return $this->fail("Compilation produced no manifest.\n", 2);
        }

        $worker = [$bin . '/strain-worker'];
        $common = [$config->projectDir, $config->phpunitXml, $cacheDir];
        // The fallback runs of the recording run --threads at a time.
        $record = [...$worker, 'record', ...$common, '--jobs=' . $threads, '--fallback-record=' . $granularity];
        if (isset($flags['fallback-all'])) {
            $record[] = '--fallback-all';
        }
        foreach ($patterns as $pattern) {
            $record[] = '--fallback=' . $pattern;
        }
        [$code, $out, $err, $signal] = $this->exec($record, false);
        if ($signal !== null) {
            return $this->fail("The recording run was ended by signal $signal\n", 2);
        }
        if ($code !== 0) {
            // A shutdown function of the project may leave its own exit code after the worker named an early end.
            $early = self::endedEarly($err, RecordRun::EARLY_END_RECORD);
            if (!$early && self::saidNothing($code, $err)) {
                ($this->write)(self::unnamedEnd('recording', $code, $out, $err), true);
            }

            return $code === 3 && !$early ? 3 : 2;
        }
        $recording = $this->readJson($cacheDir . '/recording.json');
        if (!is_array($recording['tests'] ?? null)) {
            // An early end the worker named, after which a shutdown function of the project ended the process with 0.
            return $this->fail($err . "The recording run wrote no recording.\n", 2);
        }
        $this->printFallback($recording, isset($flags['show-fallback']), isset($flags['fallback-all']), $granularity);

        $precise = isset($flags['precise']);
        $mutateArgs = [...$worker, 'mutate', ...$common, '--jobs=' . $threads, '--timeout=' . $config->timeout];
        if ($precise) {
            $mutateArgs[] = '--precise';
        }
        if (isset($flags['no-progress'])) {
            $mutateArgs[] = '--no-progress';
        }
        $states = $this->mutate([...$mutateArgs, ...(isset($flags['no-warm']) ? ['--no-warm'] : [])], $cacheDir, true, $code, $inFallback);
        // From the final recording: the mutation phase may have moved tests to the fallback run. Without a result of the
        // mutation phase, the mutants are not known.
        $written = $this->writeFallbackJson($tmpDir . '/fallback.json', $cacheDir . '/recording.json', $inFallback);
        if ($states === null) {
            return $code === 3 ? 3 : 2;
        }
        if (!$written) {
            return 3;
        }

        // Mutants that escaped only because of what the warm-up had left (a static cache, for example).
        $decidedCold = [];
        if (!isset($flags['no-warm']) && in_array('escaped', $states, true)) {
            $states = $this->recheck([...$mutateArgs, '--recheck'], $cacheDir, $states, $decidedCold);
            if ($states === null) {
                return 2;
            }
        }

        $mutants = $manifest['mutants'];
        $scores = Scores::from($states);
        try {
            $preciseScores = $precise ? null : Scores::from($this->preciseStates($mutants, $states, $cacheDir, $config->timeout));
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage() . "\n", 2);
        }
        $ignored = (int) ($manifest['ignored'] ?? 0);
        $skippedFiles = is_array($manifest['skippedFiles'] ?? null) ? $manifest['skippedFiles'] : [];
        ($this->write)(ConsoleReport::render($mutants, $states, $scores, $preciseScores, isset($flags['show-mutations']), $ignored, $skippedFiles, count($inFallback ?? []), count($decidedCold)), false);

        $jsonPath = isset($options['log-json']) ? $this->absolute($cwd, $options['log-json']) : $config->jsonLogPath;
        if ($jsonPath !== null) {
            try {
                InfectionJsonReport::write($jsonPath, InfectionJsonReport::build($mutants, $states, $ignored));
            } catch (\RuntimeException $e) {
                return $this->fail($e->getMessage() . "\n", 3);
            }
        }

        $exit = 0;
        if ($minMsi !== null && $scores->msi < $minMsi) {
            ($this->write)(sprintf("The MSI %.2f%% is below the required %.2f%%.\n", $scores->msi, $minMsi), true);
            $exit = 1;
        }
        if ($minCoveredMsi !== null && $scores->coveredMsi < $minCoveredMsi) {
            ($this->write)(sprintf("The covered code MSI %.2f%% is below the required %.2f%%.\n", $scores->coveredMsi, $minCoveredMsi), true);
            $exit = 1;
        }

        if (isset($flags['check-warm'])) {
            $cold = $this->mutate([...$mutateArgs, '--no-warm', '--no-progress'], $cacheDir, false, $code, $coldInFallback);
            if ($cold === null) {
                return $code === 3 ? 3 : 2;
            }
            // A state the recheck gave is a cold one already, and may come from more tests than this run gives the mutant.
            $different = array_keys(array_filter(array_diff_key($states, array_flip($decidedCold)), static fn (string $state, int $id): bool => ($cold[$id] ?? null) !== $state, ARRAY_FILTER_USE_BOTH));
            if ($different === []) {
                ($this->write)("Warm and cold runs agree on every mutant.\n", false);
            } else {
                $byId = array_column($mutants, null, 'id');
                ($this->write)(sprintf("%d mutant(s) differ between the warm and the cold run:\n", count($different)), true);
                foreach ($different as $id) {
                    ($this->write)(sprintf("  #%d %s:%d [%s]: warm %s, cold %s\n", $id, $byId[$id]['file'], $byId[$id]['line'], $byId[$id]['mutator'], $states[$id], $cold[$id] ?? 'missing'), true);
                }
                $exit = 1;
            }
        }

        return $exit;
    }

    /**
     * Runs the mutate mode and returns the states, or null when it failed ($code then holds the exit code; a worker ended
     * by a signal is named here). The worker gets /dev/null for its standard streams, so nothing the project prints
     * (PHP's display and log of errors, error_log(), the tests' own writes, subprocesses) reaches this run's output,
     * whatever PHP's configuration; what the worker itself says comes on descriptor REPORT_FD and is shown as its stderr
     * was. $inFallback gets the ids of the mutants a fallback run decided, null when the run failed.
     *
     * @param list<string> $command
     * @param list<int>|null $inFallback
     * @return array<int, string>|null
     */
    private function mutate(array $command, string $cacheDir, bool $showStderr, ?int &$code, ?array &$inFallback): ?array
    {
        $inFallback = null;
        @unlink($cacheDir . '/results.json');
        @unlink($cacheDir . '/fallback-mutants.json');
        [$code, , $err, $signal] = $this->exec([...$command, '--report-fd=' . self::REPORT_FD], $showStderr, true);
        // A shutdown function of the project may leave its own exit code after the worker named an early end.
        if ($code !== 0 && self::endedEarly($err, RecordRun::EARLY_END_MUTATE)) {
            $code = 2;
        }
        if ($signal !== null) {
            ($this->write)("The mutation run was ended by signal $signal\n", true);
        } elseif ($code !== 0 && self::saidNothing($code, $err)) {
            // Its standard streams are /dev/null: there is no output of it to show.
            ($this->write)(self::unnamedEnd('mutation', $code, null, $err), true);
            $code = 2;
        }
        $results = $code === 0 ? $this->readJson($cacheDir . '/results.json') : null;
        $ids = $this->readJson($cacheDir . '/fallback-mutants.json');
        if ($results === null || $ids === null || !array_is_list($ids)) {
            if ($code === 0) {
                ($this->write)(($showStderr ? '' : $err) . ($results === null
                    // An early end the worker named, after which a shutdown function of the project ended the process with 0.
                    ? "The mutation run wrote no results.\n"
                    // The worker writes it before the results; something else wrote over it, or removed it, after.
                    : sprintf("The mutation run ended with exit code 0, but its list of the mutants decided in the fallback run, %s, is not a JSON list of mutant ids.\n", $cacheDir . '/fallback-mutants.json')), true);
            }

            return null;
        }
        $inFallback = array_map('intval', $ids);
        $states = [];
        foreach ($results as $id => $state) {
            $states[(int) $id] = $state;
        }
        ksort($states);

        return $states;
    }

    /**
     * Decides the mutants that escaped again in a worker that runs no warm-up, and returns all the states with the ones it
     * changed, or null when the worker failed (said so). $decided gets the ids of those.
     *
     * @param list<string> $command
     * @param array<int, string> $states
     * @param list<int> $decided
     * @return array<int, string>|null
     */
    private function recheck(array $command, string $cacheDir, array $states, array &$decided): ?array
    {
        [$code, , $err, $signal] = $this->exec([...$command, '--report-fd=' . self::REPORT_FD], true, true);
        if ($signal !== null) {
            ($this->write)("The mutation run without the warm-up was ended by signal $signal\n", true);

            return null;
        }
        $results = $code === 0 ? $this->readJson($cacheDir . '/results.json') : null;
        $ids = $code === 0 ? $this->readJson($cacheDir . '/cold-mutants.json') : null;
        if ($results === null || $ids === null || self::endedEarly($err, RecordRun::EARLY_END_MUTATE)) {
            if (trim($err) === '') {
                ($this->write)($code === 0 ? "The mutation run without the warm-up wrote no results.\n" : self::unnamedEnd('mutation', $code, null, $err), true);
            }

            return null;
        }
        $decided = $ids;
        foreach ($ids as $id) {
            $states[(int) $id] = (string) $results[$id];
        }

        return $states;
    }

    /**
     * The states of the precise counting derived from the comparison run: the mutants the comparison mode
     * decides as escaped without running them are `uncovered` in the precise mode, and the worker's results
     * hold their precise state.
     *
     * @param list<array<string, mixed>> $mutants
     * @param array<int, string> $states
     * @return array<int, string>
     * @throws \RuntimeException when the recording is missing or unreadable
     */
    private function preciseStates(array $mutants, array $states, string $cacheDir, float $timeout): array
    {
        $recording = $this->readJson($cacheDir . '/recording.json');
        if (!is_array($recording['tests'] ?? null)) {
            throw new \RuntimeException("Cannot read $cacheDir/recording.json for the precise scores.");
        }
        $plan = MutationPlan::build($mutants, $recording, true, $timeout);
        foreach ($plan['decided'] as $id => $state) {
            if ($state === 'uncovered') {
                $states[$id] = 'uncovered';
            }
        }

        return $states;
    }

    /**
     * Runs a PHP script as a subprocess with the same binary, forwarding what it reports: its stderr, or with $reportFd
     * descriptor REPORT_FD, its standard streams then being /dev/null. The reading ends when the script has ended, also
     * while a process it started (one the tests left running) still holds the other end of a pipe.
     *
     * @param list<string> $command script and its arguments
     * @return array{int, string, string, int|null} exit code (128 + the signal for one ended by a signal), stdout, what it
     *         reported, and the signal that ended it (null: it exited)
     */
    private function exec(array $command, bool $showStderr, bool $reportFd = false): array
    {
        $descriptors = $reportFd
            ? [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], self::REPORT_FD => ['pipe', 'w']]
            : [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // The settings the fallback runs of a worker pass on as well.
        $settings = [];
        foreach (FallbackCommand::WORKER_SETTINGS as $name => $value) {
            array_push($settings, '-d', "$name=$value");
        }
        $process = proc_open([PHP_BINARY, ...$settings, ...$command], $descriptors, $pipes);
        if (!is_resource($process)) {
            ($this->write)("Cannot start a subprocess.\n", true);

            return [2, '', '', null];
        }
        $reportPipe = $reportFd ? self::REPORT_FD : 2;
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $out = '';
        $err = '';
        $open = $pipes;
        $code = null;
        $signal = null;
        $take = function ($stream, int $which) use (&$out, &$err, &$open, $reportPipe, $showStderr): void {
            while (($chunk = (string) fread($stream, 65536)) !== '') {
                if ($which === $reportPipe) {
                    $err .= $chunk;
                    // Progress characters are shown as they come, other messages always are.
                    $showStderr && ($this->write)($chunk, true);
                } else {
                    $out .= $chunk;
                }
            }
            if (feof($stream)) {
                unset($open[$which]);
            }
        };
        while ($open !== [] && $code === null) {
            $read = $open;
            $write = $except = null;
            if (stream_select($read, $write, $except, 0, 200_000) === false) {
                break;
            }
            foreach ($read as $which => $stream) {
                $take($stream, $which);
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                [$code, $signal] = $status['signaled'] ? [128 + $status['termsig'], $status['termsig']] : [$status['exitcode'], null];
                // What it wrote before it ended; a process it left behind may keep the pipe open.
                foreach ($open as $which => $stream) {
                    $take($stream, $which);
                }
            }
        }
        // Every pipe closed before its end was seen: its status, rather than proc_close()'s, tells a signal apart.
        while ($code === null && is_array($status = proc_get_status($process))) {
            if (!$status['running']) {
                [$code, $signal] = $status['signaled'] ? [128 + $status['termsig'], $status['termsig']] : [$status['exitcode'], null];
            } else {
                usleep(10_000);
            }
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        $closed = proc_close($process);
        $code ??= $closed;
        if (!$showStderr && $err !== '' && $code !== 0) {
            ($this->write)($err, true);
        }

        return [$code, $out, $err, $signal];
    }

    /**
     * @param list<string> $args
     * @return array{array<string, string>, array<string, true>, list<string>} the options with a value, the flags, and the
     *         patterns of --fallback (the one option that can be given more than once)
     */
    private function parseArguments(array $args): array
    {
        $options = [];
        $flags = [];
        $patterns = [];
        foreach ($args as $arg) {
            if (!str_starts_with($arg, '--')) {
                throw new InvalidArgumentException("Unexpected argument $arg");
            }
            [$name, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, null);
            if ($name === 'fallback' && $value !== null && $value !== '') {
                $patterns[] = $value;
            } elseif (in_array($name, self::VALUE_OPTIONS, true) && $value !== null && $value !== '') {
                $options[$name] = $value;
            } elseif (in_array($name, self::FLAG_OPTIONS, true) && $value === null) {
                $flags[$name] = true;
            } else {
                throw new InvalidArgumentException("Unknown or malformed option $arg");
            }
        }

        return [$options, $flags, $patterns];
    }

    private function usage(): string
    {
        return 'Usage: strain [--configuration=FILE] [--threads=N|max] [--min-msi=N] [--min-covered-msi=N] [--filter=PATHS]'
            . ' [--show-mutations] [--no-progress] [--precise] [--log-json=FILE] [--tmp-dir=DIR] [--no-warm] [--check-warm]'
            . ' [--fallback=PATTERN]... [--fallback-all] [--fallback-record=test|class] [--show-fallback]' . "\n";
    }

    /**
     * Whether a worker's report names an early end of it ($line). Anywhere, not only at the start of a line: in record
     * the report is the worker's stderr, where the project may have left a line unfinished before the worker wrote it.
     */
    private static function endedEarly(string $report, string $line): bool
    {
        return str_contains($report, $line);
    }

    /**
     * Whether a worker that ended with $code (not 0, not by a signal) and reported $report said nothing of why: it ends
     * with 2 or 3 only after a message of its own, so another code is one it did not choose (a fatal error where it
     * reports nothing itself, or the exit code of a shutdown function of the project), as is a report with no more
     * than progress characters.
     */
    private static function saidNothing(int $code, string $report): bool
    {
        return !in_array($code, [2, 3], true) || trim($report, ".MTE \n") === '';
    }

    /**
     * The message of a worker of $step that ended with $code and said nothing of why, with the end of what it printed on
     * its standard output, $output (null: not kept), at most OUTPUT_TAIL_LINES lines and OUTPUT_TAIL_BYTES bytes of it,
     * and, when that or its stderr ($report, shown already) shows it ran out of memory, how to give the workers more.
     */
    private static function unnamedEnd(string $step, int $code, ?string $output, string $report): string
    {
        $text = sprintf('The %s run ended with exit code %d without a message of its own.', $step, $code);
        $lines = array_slice(explode("\n", rtrim($output ?? '', "\n")), -self::OUTPUT_TAIL_LINES);
        $tail = substr(implode("\n", $lines), -self::OUTPUT_TAIL_BYTES);
        $hint = RecordRun::outOfMemory($tail) || RecordRun::outOfMemory($report) ? RecordRun::MEMORY_HINT . "\n" : '';
        if ($output === null) {
            return "$text\n$hint";
        }
        if (trim($tail) === '') {
            return "$text It printed nothing on its standard output.\n$hint";
        }

        return "$text The end of its output:\n$tail\n$hint";
    }

    /**
     * Before the mutation phase: how many tests the recording put in the fallback run and how many it excluded, each
     * by reason (most first, then alphabetically), and with $show every one of them with its reason. When every test
     * was recorded in a PHPUnit process of its own ($granularity `test`, with --fallback-all or a suite the shared
     * process cannot run), more than FALLBACK_HINT_TESTS of them, a hint of --fallback-record=class.
     *
     * @param array<string, mixed> $recording
     */
    private function printFallback(array $recording, bool $show, bool $fallbackAll, string $granularity): void
    {
        ['tests' => $tests, 'excluded' => $excluded] = self::fallbackOf($recording);
        if ($tests === [] && $excluded === []) {
            return;
        }
        $line = sprintf('Fallback run: %d tests', count($tests));
        if ($tests !== []) {
            $line .= ' (' . self::byReason($tests, static fn (string $reason): string => $reason) . ')';
        }
        if ($excluded !== []) {
            // A reason of an excluded test starts with its kind (FallbackTests::PHPT).
            $line .= sprintf('; %d tests excluded (%s)', count($excluded), self::byReason($excluded, static fn (string $reason): string => explode(':', $reason, 2)[0]));
        }
        $text = "$line\n";
        if ($show) {
            foreach ($tests as $id => $reason) {
                $text .= "  fallback: $id ($reason)\n";
            }
            foreach ($excluded as $id => $reason) {
                $text .= "  excluded: $id ($reason)\n";
            }
        }
        $wholeSuite = $tests !== [] && count($tests) === count($recording['tests'])
            && array_filter($tests, static fn (string $reason): bool => !str_starts_with($reason, FallbackTests::SHARED_UNUSABLE)) === [];
        if (($fallbackAll || $wholeSuite) && $granularity === 'test' && count($tests) > self::FALLBACK_HINT_TESTS) {
            $text .= sprintf(
                "Hint: the recording run started a PHPUnit process for each of the %d tests in the fallback run;"
                    . " --fallback-record=class starts one for each test class.\n",
                count($tests),
            );
        }
        ($this->write)($text, false);
    }

    /**
     * Writes fallback.json: the tests in the fallback run and the excluded tests of the recording, each with its reason,
     * and the ids of the mutants a fallback run decided, the key left out when the mutation phase did not end (null).
     *
     * @param list<int>|null $mutants
     * @return bool false when it could not be written (said so); true also when there is no recording to write it from
     */
    private function writeFallbackJson(string $file, string $recordingFile, ?array $mutants): bool
    {
        $recording = $this->readJson($recordingFile);
        if (!is_array($recording['tests'] ?? null)) {
            return true;
        }
        ['tests' => $tests, 'excluded' => $excluded] = self::fallbackOf($recording);
        $data = ['tests' => (object) $tests, 'excluded' => (object) $excluded];
        if ($mutants !== null) {
            $data['mutants'] = $mutants;
        }
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        if (@file_put_contents($file, $json) !== strlen($json)) {
            ($this->write)("Cannot write $file\n", true);

            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $recording
     * @return array{tests: array<string, string>, excluded: array<string, string>} test id => reason of the tests in the
     *         fallback run, in the order of the recording, and test id or file => reason of the excluded tests
     */
    private static function fallbackOf(array $recording): array
    {
        $tests = [];
        foreach ($recording['tests'] ?? [] as $id => $test) {
            if (is_string($test['fallback'] ?? null)) {
                $tests[(string) $id] = $test['fallback'];
            }
        }
        $excluded = array_map('strval', is_array($recording['excluded'] ?? null) ? $recording['excluded'] : []);

        return ['tests' => $tests, 'excluded' => $excluded];
    }

    /**
     * "label: count, …" of $reasons, by the label $label gives each reason, most first, ties alphabetically.
     *
     * @param array<string, string> $reasons
     * @param callable(string): string $label
     */
    private static function byReason(array $reasons, callable $label): string
    {
        $counts = [];
        foreach ($reasons as $reason) {
            $counts[$label($reason)] = ($counts[$label($reason)] ?? 0) + 1;
        }
        uksort($counts, static fn (string|int $a, string|int $b): int => [$counts[$b], (string) $a] <=> [$counts[$a], (string) $b]);

        return implode(', ', array_map(static fn (string|int $reason, int $count): string => "$reason: $count", array_keys($counts), $counts));
    }

    private function threads(int|string $value): int
    {
        if ($value === 'max') {
            return $this->cpuCount();
        }
        $threads = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($threads === false) {
            throw new InvalidArgumentException('--threads must be a positive integer or "max"');
        }

        return $threads;
    }

    /**
     * @param array<string, string> $options
     */
    private function percentage(array $options, string $name, ?float $default): ?float
    {
        if (!isset($options[$name])) {
            return $default;
        }
        $value = filter_var($options[$name], FILTER_VALIDATE_FLOAT);
        if ($value === false || $value < 0 || $value > 100) {
            throw new InvalidArgumentException("--$name must be a number between 0 and 100");
        }

        return (float) $value;
    }

    private function cpuCount(): int
    {
        if (is_readable('/proc/cpuinfo')) {
            $count = preg_match_all('/^processor\s*:/m', (string) file_get_contents('/proc/cpuinfo'));
            if ($count > 0) {
                return $count;
            }
        }
        $count = (int) trim((string) @shell_exec(PHP_OS_FAMILY === 'Darwin' ? 'sysctl -n hw.ncpu 2>/dev/null' : 'nproc 2>/dev/null'));

        return max(1, $count);
    }

    private function absolute(string $base, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $base . '/' . $path;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJson(string $file): ?array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : null;
    }

    private function fail(string $message, int $code): int
    {
        ($this->write)($message, true);

        return $code;
    }
}
