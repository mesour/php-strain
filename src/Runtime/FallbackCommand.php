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

    /**
     * @param string $jobFile where the job was written (FallbackJob::toFile())
     * @param string $iniDir from prepareIniDir()
     * @param int $major the PHPUnit major of the project; the options and the filter are the same on every supported one
     * @return array{argv: list<string>, env: array<string, string>} to be started from the project directory
     */
    public static function for(FallbackJob $job, string $jobFile, string $iniDir, int $major): array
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
            // Nothing is written into the project: no result cache, no coverage report it may configure.
            '--do-not-cache-result',
            '--no-coverage',
        );
        // A risky test or a warning fails the run as it fails the shared process, which follows Infection: it adds
        // failOnRisky="true" and failOnWarning="true" when the configuration file leaves them out. The other issues
        // follow the configuration in both. --fail-on-risky and --fail-on-warning are options of PHPUnit 10.5 to 13.5.
        foreach (PhpUnitAdapter::failOnSetByInfection($job->phpunitXml) as $name) {
            $argv[] = '--fail-on-' . strtolower($name);
        }

        $env = getenv();
        $env[self::JOB_ENV] = $jobFile;
        // Unset, PHP scans its compiled-in directory: a leading empty element keeps it. Set but empty, PHP scans none,
        // and adding an element must not turn the compiled-in one back on.
        $env['PHP_INI_SCAN_DIR'] = ($env['PHP_INI_SCAN_DIR'] ?? null) === '' ? $iniDir : ($env['PHP_INI_SCAN_DIR'] ?? '') . ':' . $iniDir;

        return ['argv' => $argv, 'env' => $env];
    }

    /**
     * Writes <workDir>/fallback-ini/strain.ini, which makes PHP load the tool's prepend file and sets WORKER_SETTINGS.
     * The auto_prepend_file of the running PHP, which this one replaces, is recorded by each job
     * (FallbackJob::$prependFile) and required by the prepend file after its own work.
     *
     * @return string the directory to add to PHP_INI_SCAN_DIR
     */
    public static function prepareIniDir(string $workDir): string
    {
        $dir = $workDir . '/fallback-ini';
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create the directory $dir.");
        }
        // The worker's settings as well: PHPUnit passes no -d setting of its own process to the children it starts, and
        // this directory, the last one PHP scans, is read by them all.
        $ini = 'auto_prepend_file="' . __DIR__ . '/fallback-prepend.php"' . "\n";
        foreach (self::WORKER_SETTINGS as $name => $value) {
            $ini .= "$name=$value\n";
        }
        if (@file_put_contents($dir . '/strain.ini', $ini) !== strlen($ini)) {
            throw new \RuntimeException("Cannot write $dir/strain.ini.");
        }

        return $dir;
    }
}
