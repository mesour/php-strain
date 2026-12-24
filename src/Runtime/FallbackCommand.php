<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * The command of a fallback run: the project's own vendor/bin/phpunit for exactly the job's tests, with the tool's
 * prepend file (fallback-prepend.php) loaded by every PHP process of the run, PHPUnit's own and the children PHPUnit
 * starts for isolated tests: PHP_INI_SCAN_DIR, which they all inherit, gets one more directory, whose ini file sets
 * auto_prepend_file. PHPT tests are not reached: PHPUnit starts their processes with -d auto_prepend_file=.
 *
 * Which issues of a passing test fail the run is decided as in the shared process: failOnRisky and failOnWarning are
 * added as Infection adds them (see PhpUnitAdapter::failOnSetByInfection()), the rest follows the configuration.
 *
 * PHP settings: a fallback process reads the same ini files as the worker (php.ini, PHPRC, PHP_INI_SCAN_DIR) and gets
 * the settings RunCommand starts every worker with (WORKER_SETTINGS), on the command line and, for the children
 * PHPUnit starts, which get no -d setting of its process, in the ini directory. Other -d settings are not passed on: PHP
 * gives no list of the -d values a process was started with ($_SERVER['argv'] does not hold them, and ini_get_all()
 * does not tell them from ini-file values), and bin/strain passes none of its own to the worker either. So the -d
 * settings of `php -d … bin/strain` reach neither the workers nor the fallback processes; ini files and
 * PHP_INI_SCAN_DIR reach both.
 */
final class FallbackCommand
{
    /** The PHP settings RunCommand starts every worker with, on the command line. */
    public const WORKER_SETTINGS = ['opcache.enable_cli' => '0'];

    /** The environment variable naming the job file; without it the prepend file does nothing. */
    public const JOB_ENV = 'STRAIN_FALLBACK_JOB';

    /** @var array<string, string>|null see keepEnvironment() */
    private static ?array $environment = null;

    /**
     * @param string $jobFile where the job was written (FallbackJob::toFile())
     * @param string $iniDir from prepareIniDir()
     * @param int $major the PHPUnit major of the project; the filter is the same on every supported one, and so are the
     *                   options but the random seed's
     * @param int|null $randomSeed the seed of the recording's random order (PhpUnitAdapter::randomSeed()), which orders
     *                             the run as the shared process is ordered; null = the configuration's order
     * @param bool $coverage an extension of the configuration requires code coverage collection
     *                       (PhpUnitAdapter::requiresCodeCoverage()): PHPUnit 10.5 to 12 then end a run with --no-coverage
     *                       and no coverage report with an error of their own, so where PHP has a coverage driver (PCOV,
     *                       Xdebug) the run writes the PHP report to <outDir>/coverage.php, which --no-coverage leaves (it
     *                       turns off the reports of the configuration only), and PHPUnit collects the coverage, as in its
     *                       own run; without a driver PHPUnit cannot collect it either way
     * @return array{argv: list<string>, env: array<string, string>} to be started from the project directory
     */
    public static function for(FallbackJob $job, string $jobFile, string $iniDir, int $major, ?int $randomSeed = null, bool $coverage = false): array
    {
        $argv = [PHP_BINARY];
        foreach (self::WORKER_SETTINGS as $name => $value) {
            array_push($argv, '-d', "$name=$value");
        }
        array_push(
            $argv,
            $job->projectDir . '/vendor/bin/phpunit',
            '--configuration',
            $job->phpunitXml,
            '--filter',
            FallbackTests::filter($job->tests, $major),
            '--log-junit',
            $job->outDir . '/junit.xml',
            // Nothing is written into the project: no test run history, no log or coverage report it may configure.
            ...self::quietOptions($job, $major),
        );
        if ($coverage && (extension_loaded('pcov') || extension_loaded('xdebug'))) {
            $argv[] = '--coverage-php=' . $job->outDir . '/coverage.php';
        }
        // A risky test or a warning fails the run as it fails the shared process, which follows Infection: it adds
        // failOnRisky="true" and failOnWarning="true" when the configuration file leaves them out. The other issues
        // follow the configuration in both. --fail-on-risky and --fail-on-warning are options of PHPUnit 10.5 to 13.5.
        foreach (PhpUnitAdapter::failOnSetByInfection($job->phpunitXml) as $name) {
            $argv[] = '--fail-on-' . strtolower($name);
        }
        array_push($argv, ...self::seedOptions($major, $randomSeed));

        return ['argv' => $argv, 'env' => self::environment($jobFile, $iniDir)];
    }

    /**
     * The command of the run that lists the tests and runs none of them (--list-tests): PHPUnit runs the bootstrap and
     * builds the suite, data providers included, as every fallback run does before its tests; in record mode it gives
     * what the shared process reaches outside of tests when no test runs there (the worker's --fallback-all). The
     * job's tests are not used.
     *
     * @return array{argv: list<string>, env: array<string, string>} to be started from the project directory
     */
    public static function forListing(FallbackJob $job, string $jobFile, string $iniDir, int $major, ?int $randomSeed = null): array
    {
        $argv = [PHP_BINARY];
        foreach (self::WORKER_SETTINGS as $name => $value) {
            array_push($argv, '-d', "$name=$value");
        }
        array_push(
            $argv,
            $job->projectDir . '/vendor/bin/phpunit',
            '--configuration',
            $job->phpunitXml,
            '--list-tests',
            ...self::quietOptions($job, $major),
            ...self::seedOptions($major, $randomSeed),
        );

        return ['argv' => $argv, 'env' => self::environment($jobFile, $iniDir)];
    }

    /**
     * Keeps this process's environment as it is now, for every fallback run it starts later; the worker calls it at its
     * start, before any code of the project runs. A fallback run then starts from the environment the worker was given,
     * as PHPUnit's own run starts, not from what the bootstrap or the shared tests run before it changed with putenv()
     * (in the recording run, and in the mutation phase's parent, whose warm-up runs shared tests). Without it, the
     * environment at the start of each fallback run is taken.
     */
    public static function keepEnvironment(): void
    {
        self::$environment ??= getenv();
    }

    /** @return array<string, string> the kept environment (keepEnvironment()) or this process's, with the job and the ini directory */
    private static function environment(string $jobFile, string $iniDir): array
    {
        $env = self::$environment ?? getenv();
        $env[self::JOB_ENV] = $jobFile;
        // Unset, PHP scans its compiled-in directory: a leading empty element keeps it. Set but empty, PHP scans none,
        // and adding an element must not turn the compiled-in one back on.
        $env['PHP_INI_SCAN_DIR'] = ($env['PHP_INI_SCAN_DIR'] ?? null) === '' ? $iniDir : ($env['PHP_INI_SCAN_DIR'] ?? '') . ':' . $iniDir;

        return $env;
    }

    /**
     * The options that keep a run from writing into the project, each accepted without a deprecation by its major:
     * - no test run history (result cache) there: on PHPUnit 10.5 to 12.5 --do-not-cache-result; PHPUnit 13.5 deprecates
     *   that option (a test runner deprecation, which fails the run under failOnPhpunitDeprecation) and warns, when
     *   no history is recorded, about an order by defects or duration (executionOrder="defects", as in the
     *   configuration it generates; a test runner warning, which fails the run under failOnPhpunitWarning), so it
     *   records its history, empty at the start as the shared process has none, in a cache directory of the run's own
     *   (--cache-directory, which also holds its test index and code coverage cache);
     * - no code coverage report and no log the configuration may name (--no-coverage, --no-logging); both turn off the
     *   configuration's reports and logs only, so --log-junit and --coverage-php of the command line are written, on
     *   every supported major (PHPUnit's Merger takes a log or report given on the command line before it looks at
     *   --no-logging or --no-coverage).
     *
     * @return list<string>
     */
    private static function quietOptions(FallbackJob $job, int $major): array
    {
        return [
            $major >= 13 ? '--cache-directory=' . $job->outDir . '/phpunit-cache' : '--do-not-cache-result',
            '--no-coverage',
            '--no-logging',
        ];
    }

    /**
     * The options that give a run the random order of the seed, as the shared process gets it (PhpUnitAdapter::boot()):
     * --random-seed on PHPUnit 13, which seeds the random numbers of each test too (its --random-order-seed is
     * deprecated); --random-order-seed on 10.5 to 12.5, with --order-by=random, as 12.5 warns about the seed without
     * an order given on the command line, and the warning fails the run. A seed exists only for a random order, so
     * --order-by=random changes nothing else.
     *
     * @return list<string>
     */
    private static function seedOptions(int $major, ?int $randomSeed): array
    {
        return match (true) {
            $randomSeed === null => [],
            $major >= 13 => ['--random-seed=' . $randomSeed],
            default => ['--order-by=random', '--random-order-seed=' . $randomSeed],
        };
    }

    /**
     * Writes <workDir>/fallback-ini/strain.ini, which makes PHP load the tool's prepend file and sets WORKER_SETTINGS.
     * The auto_prepend_file of the running PHP, which this one replaces, is recorded by each job
     * (FallbackJob::$prependFile) and required by the prepend file after its own work.
     *
     * Every PHP process of a fallback run reads the file when it starts, also while the mutation parent calls this again
     * (a recording of the tests Reassignment moves) with fallback runs of other mutants alive: a file that already holds
     * the content is left as it is, and one that does not is replaced whole (written beside it, then renamed over it), so
     * that no process ever reads it half-written and runs without the prepend file, over the original sources.
     *
     * @param string $prependFile the prepend file to load; another one only for tests
     * @return string the directory to add to PHP_INI_SCAN_DIR
     * @throws \RuntimeException when the directory or the file cannot be written, or the path of the prepend file cannot
     *                           be written into an ini file
     */
    public static function prepareIniDir(string $workDir, string $prependFile = __DIR__ . '/fallback-prepend.php'): string
    {
        $dir = $workDir . '/fallback-ini';
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create the directory $dir.");
        }
        // The worker's settings as well: PHPUnit passes no -d setting of its own process to the children it starts, and
        // this directory, the last one PHP scans, is read by them all.
        $ini = 'auto_prepend_file=' . self::iniString($prependFile) . "\n";
        foreach (self::WORKER_SETTINGS as $name => $value) {
            $ini .= "$name=$value\n";
        }
        $file = $dir . '/strain.ini';
        if (@file_get_contents($file) === $ini) {
            return $dir;
        }
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $ini) !== strlen($ini) || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write $file.");
        }

        return $dir;
    }

    /**
     * Why the fallback runs of this copy of the tool cannot start (prepareIniDir() would refuse its path), or null; the
     * worker checks it before any work and exits with 3, as for another unusable environment.
     */
    public static function unusablePrependFile(string $prependFile = __DIR__ . '/fallback-prepend.php'): ?string
    {
        try {
            self::iniString($prependFile);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * $value as a double-quoted string of an ini file that PHP reads back as it is: in one, \ escapes the next character
     * and ${…} is replaced by a setting or an environment variable, so \, " and $ are escaped. No ini line can hold a line
     * break or a NUL byte.
     *
     * @throws \RuntimeException for a value with a line break or a NUL byte
     */
    private static function iniString(string $value): string
    {
        if (strpbrk($value, "\n\r\0") !== false) {
            throw new \RuntimeException(sprintf(
                'php-strain cannot run fallback runs from %s: its path holds a line break or a NUL byte, which PHP cannot read'
                . ' from an ini file. Install php-strain in a directory whose path has neither.',
                json_encode(dirname($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ));
        }

        return '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$']) . '"';
    }
}
