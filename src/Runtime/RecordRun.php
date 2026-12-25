<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Runs the whole suite once over the record variants and notes, per test, which mutation points
 * and probes were reached and how long it took. Hits that happen between tests (data providers,
 * class-level hooks, loading) are not attributable to a test and are reported as outside points.
 * The fallback tests, which build() leaves out, are recorded by FallbackRecord and added by merge().
 */
final class RecordRun
{
    /**
     * How the worker's report starts the line that names an early end (exit() or a fatal error) of the record or the
     * mutate mode; bin/strain ends such a run with exit code 2, whatever the exit code a shutdown function left.
     */
    public const EARLY_END_RECORD = 'Recording run failed: the PHP process ended before the recording was complete';

    public const EARLY_END_MUTATE = 'Mutation run failed: the PHP process ended before the run was complete';

    /**
     * What a worker's report adds to a fatal error that is out of memory (see memoryHint()): the workers' limit is the
     * project's PHP configuration, which `-d` of bin/strain's command line does not change (README, "PHP settings of
     * fallback processes").
     */
    public const MEMORY_HINT = 'The workers run with the memory_limit of PHP\'s ini files: php -d memory_limit=… vendor/bin/strain'
        . ' does not reach them. Raise it in an ini file, for example memory_limit=512M in a file of a directory added'
        . ' with PHP_INI_SCAN_DIR=:/that/directory (see "PHP settings of fallback processes" in the README).';

    /** The longest part of a fatal error's message a report gives (its first line only). */
    private const FATAL_MESSAGE_MAX = 1000;

    public function __construct(private readonly PhpUnitAdapter $adapter) {}

    /**
     * Whether $error, as error_get_last() returns it, is a fatal error, one that ended the process.
     *
     * @param array{type: int, message: string, file: string, line: int}|null $error
     */
    public static function isFatal(?array $error): bool
    {
        return $error !== null && ($error['type'] & (E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_PARSE)) !== 0;
    }

    /**
     * Writes $data as JSON (JSON_UNESCAPED_SLASHES and $flags), the same bytes json_encode() gives, into $target through a
     * temporary file next to it that is renamed. The JSON is written in pieces, each value of the top two levels on its
     * own (each test of a recording), so that it is never held whole: next to a large recording, the whole of it could
     * be more than the memory left.
     *
     * @param array<mixed> $data
     * @return bool false when the file cannot be written (the temporary file is removed)
     * @throws \JsonException when a value cannot be encoded
     */
    public static function writeJson(string $target, array $data, int $flags = 0): bool
    {
        $flags |= JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES;
        $tmp = $target . '.' . getmypid() . '.tmp';
        $stream = @fopen($tmp, 'w');
        if ($stream === false) {
            return false;
        }
        $ok = true;
        $write = static function (string $piece) use ($stream, &$ok): void {
            $ok = $ok && @fwrite($stream, $piece) === strlen($piece);
        };
        try {
            self::writeJsonPieces($data, $flags, 2, $write);
        } catch (\Throwable $e) {
            @fclose($stream);
            @unlink($tmp);
            throw $e;
        }
        $ok = @fclose($stream) && $ok;
        if (!$ok || !@rename($tmp, $target)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /**
     * @param array<mixed> $data
     * @param \Closure(string): void $write
     */
    private static function writeJsonPieces(array $data, int $flags, int $levels, \Closure $write): void
    {
        // As json_encode(): a list is an array (an empty array included) unless JSON_FORCE_OBJECT, anything else an object.
        $list = array_is_list($data) && ($flags & JSON_FORCE_OBJECT) === 0;
        $write($list ? '[' : '{');
        $first = true;
        foreach ($data as $key => $value) {
            $write(($first ? '' : ',') . ($list ? '' : json_encode((string) $key, $flags) . ':'));
            $first = false;
            if (is_array($value) && $levels > 1) {
                self::writeJsonPieces($value, $flags, $levels - 1, $write);
            } else {
                $write(json_encode($value, $flags));
            }
        }
        $write($list ? ']' : '}');
    }

    /** Whether $text holds PHP's message of a fatal error for an exhausted memory_limit. */
    public static function outOfMemory(string $text): bool
    {
        return preg_match('/Allowed memory size of \d+ bytes exhausted/', $text) === 1;
    }

    /**
     * ` Fatal error: <message> in <file> on line <line>.` of a fatal error as error_get_last() returns it: the first line
     * of its message only (an uncaught exception's carries its stack trace), at most FATAL_MESSAGE_MAX bytes of it.
     *
     * @param array{type: int, message: string, file: string, line: int} $error
     */
    public static function fatalErrorText(array $error): string
    {
        $message = (string) strtok($error['message'], "\n");
        if (strlen($message) > self::FATAL_MESSAGE_MAX) {
            $message = substr($message, 0, self::FATAL_MESSAGE_MAX) . '…';
        }

        return sprintf(' Fatal error: %s in %s on line %d.', $message, $error['file'], $error['line']);
    }

    /**
     * Extensions the worker needs that are missing from $loaded.
     *
     * @param list<string> $loaded names as returned by get_loaded_extensions()
     * @return list<string>
     */
    public static function missingExtensions(array $loaded): array
    {
        $have = array_map('strtolower', $loaded);

        return array_values(array_filter(['pcntl', 'posix'], static fn (string $e): bool => !in_array($e, $have, true)));
    }

    /**
     * Why a project directory cannot be run: it has no vendor/autoload.php, the only autoloader the worker loads.
     * The project directory is the directory of the configuration file.
     */
    public static function autoloaderMissingMessage(string $projectDir): string
    {
        return sprintf(
            '%s/vendor/autoload.php was not found: the configuration file must be in the project root, next to vendor/'
            . ' (a custom Composer vendor-dir is not supported).',
            rtrim($projectDir, '/'),
        );
    }

    /**
     * The recording with the fallback tests (FallbackRecord::run()) and the excluded tests (PhpUnitAdapter::
     * excludedTests()) added: a fallback test is an entry of `tests` like a shared one, with its reason in `fallback`,
     * the excluded tests are under `excluded` (only when there are any). The outside points stay the shared run's.
     *
     * @param array{tests: array<string, array<string, mixed>>, classes: array<string, array{overheadMs: float}>, outsidePoints: list<int>} $recording
     * @param array{tests: array<string, array<string, mixed>>, classes: array<string, array{overheadMs: float}>} $fallback
     * @param array<string, string> $excluded test id or file => reason
     * @return array<string, mixed>
     */
    public static function merge(array $recording, array $fallback, array $excluded): array
    {
        $recording['tests'] += $fallback['tests'];
        // A class with shared tests keeps its overhead; the time of a fallback test includes its process's.
        $recording['classes'] += $fallback['classes'];
        if ($excluded !== []) {
            $recording['excluded'] = $excluded;
        }

        return $recording;
    }

    /** True when opcache could serve a cached original instead of the replacement file. */
    public static function opcacheEnabledForCli(): bool
    {
        return extension_loaded('Zend OPcache')
            && filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * `classes` holds, per class, the time its run took beyond its tests (class-level hooks, building
     * and tearing down test objects), which a child pays for every class it selects. Points, probes
     * and outside points and probes are ascending. The outside probes, what was hit outside of any test (loading, the
     * data providers, class-level hooks), matter only to fallback tests (see MutationPlan::build()), also to those the
     * mutation phase moves there (Reassignment); the worker keeps them in every recording.
     *
     * @return array{tests: array<string, array{class: string, ms: float, points: list<int>, probes: list<int>, depends: list<string>}>, classes: array<string, array{overheadMs: float}>, outsidePoints: list<int>, outsideProbes: list<int>}
     * @throws BaselineFailed when a test failed or warned, a class-level hook errored or PHPUnit emitted a test runner
     *                        issue that fails its run (see PhpUnitAdapter::runnerIssues())
     */
    public function run(): array
    {
        $outside = [];
        $outsideProbes = [];
        $takeOutside = static function () use (&$outside, &$outsideProbes): void {
            ['hits' => $hits, 'probes' => $probes] = M::take();
            foreach ($hits as $id) {
                $outside[$id] = true;
            }
            foreach ($probes as $probe) {
                $outsideProbes[$probe] = true;
            }
        };

        $takeOutside();
        $classes = $this->adapter->build();
        $dependencies = $this->adapter->dependencies();
        $takeOutside();

        $tests = [];
        $overheads = [];
        $failures = [];
        foreach ($classes as $class => $_ids) {
            $testsMs = 0.0;
            $started = hrtime(true);
            $ok = $this->adapter->runClass(
                $class,
                null,
                $takeOutside,
                static function (string $id, Outcome $outcome, float $ms) use ($class, $dependencies, &$tests, &$failures, &$testsMs): void {
                    $testsMs += $ms;
                    ['hits' => $hits, 'probes' => $probes] = M::take();
                    if ($outcome === Outcome::Fail || $outcome === Outcome::Warned) {
                        $failures[] = sprintf('%s (%s)', $id, $outcome->value);
                    }
                    $tests[$id] = [
                        'class' => $class,
                        'ms' => $ms,
                        'points' => $outcome === Outcome::Skipped ? [] : $hits,
                        'probes' => $outcome === Outcome::Skipped ? [] : $probes,
                        'depends' => $dependencies[$id] ?? [],
                    ];
                },
            );
            $overheads[$class] = ['overheadMs' => max(0.0, (hrtime(true) - $started) / 1e6 - $testsMs)];
            $takeOutside();
            if (!$ok) {
                $failures[] = sprintf('%s (class-level hook errored)', $class);
            }
        }

        // The run's end events, after the last class as in PHPUnit's run; what the extensions raise there counts too.
        $this->adapter->finish();
        // Test runner issues PHPUnit emitted while the tests ran fail its whole run.
        $failures = [...$failures, ...$this->adapter->runnerIssues()];
        if ($failures !== []) {
            throw new BaselineFailed($failures);
        }

        $outsidePoints = array_keys($outside);
        sort($outsidePoints);
        $outsideProbes = array_keys($outsideProbes);
        sort($outsideProbes);

        return ['tests' => $tests, 'classes' => $overheads, 'outsidePoints' => $outsidePoints, 'outsideProbes' => $outsideProbes];
    }
}
