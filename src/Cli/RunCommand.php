<?php

declare(strict_types=1);

namespace Strain\Cli;

use InvalidArgumentException;
use Strain\Config\InfectionConfig;
use Strain\Report\ConsoleReport;
use Strain\Report\InfectionJsonReport;
use Strain\Report\Scores;
use Strain\Runtime\FallbackCommand;
use Strain\Runtime\MutationPlan;

/**
 * `strain`: reads the Infection configuration, runs compile, record and mutate as subprocesses and reports.
 * Exit codes: 0 ok, 1 score below the minimum (or --check-warm found differences),
 * 2 baseline tests failed or an engine step failed, 3 missing extension or invalid configuration/usage.
 */
final class RunCommand
{
    private const VALUE_OPTIONS = ['configuration', 'threads', 'min-msi', 'min-covered-msi', 'filter', 'tmp-dir', 'log-json'];
    private const FLAG_OPTIONS = ['show-mutations', 'no-progress', 'precise', 'no-warm', 'check-warm'];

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
            [$options, $flags] = $this->parseArguments($args);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage() . "\n" . $this->usage(), 3);
        }
        if (isset($flags['check-warm'], $flags['no-warm'])) {
            return $this->fail("--check-warm compares a warm and a cold run, so it cannot be combined with --no-warm\n" . $this->usage(), 3);
        }

        $missing = \Strain\Runtime\RecordRun::missingExtensions($this->loadedExtensions ?? get_loaded_extensions());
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
            return $this->fail(\Strain\Runtime\RecordRun::autoloaderMissingMessage($config->projectDir) . "\n", 3);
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
        foreach (['manifest.json', 'recording.json', 'results.json'] as $stale) {
            if (!@unlink("$cacheDir/$stale") && file_exists("$cacheDir/$stale")) {
                return $this->fail("Cannot remove $cacheDir/$stale of an earlier run\n", 3);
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
        [$code] = $this->exec([...$worker, 'record', ...$common, '--jobs=' . $threads], false);
        if ($code !== 0) {
            return $code === 3 ? 3 : 2;
        }

        $precise = isset($flags['precise']);
        $mutateArgs = [...$worker, 'mutate', ...$common, '--jobs=' . $threads, '--timeout=' . $config->timeout];
        if ($precise) {
            $mutateArgs[] = '--precise';
        }
        if (isset($flags['no-progress'])) {
            $mutateArgs[] = '--no-progress';
        }
        $states = $this->mutate([...$mutateArgs, ...(isset($flags['no-warm']) ? ['--no-warm'] : [])], $cacheDir, true, $code);
        if ($states === null) {
            return $code === 3 ? 3 : 2;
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
        ($this->write)(ConsoleReport::render($mutants, $states, $scores, $preciseScores, isset($flags['show-mutations']), $ignored, $skippedFiles), false);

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
            $cold = $this->mutate([...$mutateArgs, '--no-warm', '--no-progress'], $cacheDir, false, $code);
            if ($cold === null) {
                return $code === 3 ? 3 : 2;
            }
            $different = array_keys(array_filter($states, static fn (string $state, int $id): bool => ($cold[$id] ?? null) !== $state, ARRAY_FILTER_USE_BOTH));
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
     * Runs the mutate mode and returns the states, or null when it failed ($code then holds the exit code).
     * The worker gets /dev/null for its standard streams, so nothing the project prints (PHP's display and log of
     * errors, error_log(), the tests' own writes, subprocesses) reaches this run's output, whatever PHP's
     * configuration; what the worker itself says comes on descriptor 3 and is shown as its stderr was.
     *
     * @param list<string> $command
     * @return array<int, string>|null
     */
    private function mutate(array $command, string $cacheDir, bool $showStderr, ?int &$code): ?array
    {
        @unlink($cacheDir . '/results.json');
        [$code] = $this->exec([...$command, '--report-fd=3'], $showStderr, true);
        $results = $code === 0 ? $this->readJson($cacheDir . '/results.json') : null;
        if ($results === null) {
            return null;
        }
        $states = [];
        foreach ($results as $id => $state) {
            $states[(int) $id] = $state;
        }
        ksort($states);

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
     * descriptor 3, its standard streams then being /dev/null. The reading ends when the script has ended, also while a
     * process it started (one the tests left running) still holds the other end of a pipe.
     *
     * @param list<string> $command script and its arguments
     * @return array{int, string} exit code and stdout
     */
    private function exec(array $command, bool $showStderr, bool $reportFd = false): array
    {
        $descriptors = $reportFd
            ? [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => ['pipe', 'w']]
            : [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // The settings the fallback runs of a worker pass on as well.
        $settings = [];
        foreach (FallbackCommand::WORKER_SETTINGS as $name => $value) {
            array_push($settings, '-d', "$name=$value");
        }
        $process = proc_open([PHP_BINARY, ...$settings, ...$command], $descriptors, $pipes);
        if (!is_resource($process)) {
            ($this->write)("Cannot start a subprocess.\n", true);

            return [2, ''];
        }
        $reportPipe = $reportFd ? 3 : 2;
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $out = '';
        $err = '';
        $open = $pipes;
        $code = null;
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
                $code = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
                // What it wrote before it ended; a process it left behind may keep the pipe open.
                foreach ($open as $which => $stream) {
                    $take($stream, $which);
                }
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

        return [$code, $out];
    }

    /**
     * @param list<string> $args
     * @return array{array<string, string>, array<string, true>}
     */
    private function parseArguments(array $args): array
    {
        $options = [];
        $flags = [];
        foreach ($args as $arg) {
            if (!str_starts_with($arg, '--')) {
                throw new InvalidArgumentException("Unexpected argument $arg");
            }
            [$name, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, null);
            if (in_array($name, self::VALUE_OPTIONS, true) && $value !== null && $value !== '') {
                $options[$name] = $value;
            } elseif (in_array($name, self::FLAG_OPTIONS, true) && $value === null) {
                $flags[$name] = true;
            } else {
                throw new InvalidArgumentException("Unknown or malformed option $arg");
            }
        }

        return [$options, $flags];
    }

    private function usage(): string
    {
        return 'Usage: strain [--configuration=FILE] [--threads=N|max] [--min-msi=N] [--min-covered-msi=N] [--filter=PATHS]'
            . ' [--show-mutations] [--no-progress] [--precise] [--log-json=FILE] [--tmp-dir=DIR] [--no-warm] [--check-warm]' . "\n";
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
