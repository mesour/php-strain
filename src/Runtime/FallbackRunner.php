<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Starts and reads the fallback runs of the mutation phase (see ForkRunner): for one mutant and one class of its fallback
 * tests (MutationPlan's `fallback`), the project's own PHPUnit in a new process over the mutate variant of the compiled
 * sources (FallbackJob, FallbackCommand, FallbackResult).
 *
 * Each run gets a fresh, empty directory <workDir>/fallback/mutant-<id>/<n> (n counts the runs of the mutant), its job
 * file <n>.job.json and PHPUnit's output <n>.stdout and <n>.stderr beside it. prepare() removes what an earlier mutation
 * run left there.
 *
 * The process is forked from the caller and becomes the leader of a session of its own (posix_setsid()), so that every
 * process it starts (PHPUnit's children for isolated tests, whatever a test starts) can be killed with it: a SIGKILL to
 * the negative pid reaches its whole process group. Before it runs PHPUnit it closes the descriptors 3 to 9 it inherited
 * (the worker's report descriptor, 9 under bin/strain, and the verdict sockets of other children among them; PHP cannot
 * close a descriptor by number, so a /bin/sh in between does it, replaced by PHP with exec; dash, a common /bin/sh, names
 * descriptors 0 to 9 only) and puts its standard streams on /dev/null and the two output files.
 */
final class FallbackRunner
{
    /** Closes the inherited descriptors 3 to 9, then replaces itself with the command ($3…), stdout in $1, stderr in $2. */
    private const EXEC = 'exec 3>&- 4>&- 5>&- 6>&- 7>&- 8>&- 9>&-; out=$1; err=$2; shift 2; exec "$@" </dev/null >"$out" 2>"$err"';

    /**
     * How long past its limit a process of a run ends itself by its alarm (see start()): long enough that the caller,
     * which kills the run at the limit, comes first also on a loaded host.
     */
    public const ALARM_MARGIN_SECONDS = 5;

    /** @var array<int, int> mutant id => how many runs it started */
    private array $runs = [];

    private ?string $iniDir = null;

    /**
     * @param string $mapFile the manifest of the compiled sources (<cacheDir>/manifest.json)
     * @param int $major the PHPUnit major of the project
     * @param int|null $randomSeed the recording's random seed, see FallbackCommand::for()
     * @param bool $coverage an extension requires code coverage collection, see FallbackCommand::for()
     */
    public function __construct(
        private readonly string $workDir,
        private readonly string $mapFile,
        private readonly string $projectDir,
        private readonly string $phpunitXml,
        private readonly int $major,
        private readonly ?int $randomSeed = null,
        private readonly bool $coverage = false,
    ) {
    }

    /**
     * Removes the directories <workDir>/fallback/mutant-* an earlier mutation run left and writes the ini directory of
     * the runs; once per mutation run, before the first start().
     */
    public function prepare(): void
    {
        foreach (glob($this->workDir . '/fallback/mutant-*', GLOB_NOSORT) ?: [] as $dir) {
            self::removeDir($dir);
        }
        $this->iniDir = FallbackCommand::prepareIniDir($this->workDir);
        $this->runs = [];
    }

    /**
     * Forks the fallback run of one class of the mutant's fallback tests. The child never returns: it starts a session
     * of its own and execs PHPUnit, or, when that fails, leaves an error file in the run's directory and kills itself.
     *
     * Every process of the run ends itself by its alarm ALARM_MARGIN_SECONDS after $limit, counted from its own start
     * (FallbackJob's alarm), which bounds the run when the caller is gone. The caller takes its deadline before calling
     * this, $limit seconds on, and kills the run there: the alarm of PHPUnit's process comes later, and that of each
     * child it starts later still, so an alarm ends a run only when the caller did not kill it at its deadline.
     *
     * @param array{class: string, tests: list<string>} $class the class and the tests to run, those of other classes
     *                                                       it depends on included
     * @param int $limit seconds, the run's time limit
     * @return array{pid: int, job: FallbackJob}
     * @throws \RuntimeException when the run's directory or job cannot be written, or the fork fails
     */
    public function start(int $mutant, array $class, int $limit): array
    {
        if ($this->iniDir === null) {
            $this->prepare();
        }
        $n = $this->runs[$mutant] ?? 0;
        $this->runs[$mutant] = $n + 1;
        $dir = sprintf('%s/fallback/mutant-%d', $this->workDir, $mutant);
        $outDir = "$dir/$n";
        if (!@mkdir($outDir, 0777, true) && !is_dir($outDir)) {
            throw new \RuntimeException("Cannot create the directory $outDir.");
        }
        // What a run leaves there decides its result, so it must start empty.
        if (array_diff((array) @scandir($outDir), ['.', '..']) !== []) {
            throw new \RuntimeException("The directory of a fallback run is not empty: $outDir.");
        }

        $tests = [];
        foreach ($class['tests'] as $test) {
            $tests[(string) strstr($test, '::', true)][] = $test;
        }
        $job = new FallbackJob('mutate', $mutant, $this->mapFile, $outDir, $this->projectDir, $this->phpunitXml, $tests, alarm: $limit + self::ALARM_MARGIN_SECONDS);
        $jobFile = "$dir/$n.job.json";
        $job->toFile($jobFile);
        ['argv' => $argv, 'env' => $env] = FallbackCommand::for($job, $jobFile, (string) $this->iniDir, $this->major, $this->randomSeed, $this->coverage);

        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('Cannot fork a fallback run: ' . pcntl_strerror(pcntl_get_last_error()));
        }
        if ($pid === 0) {
            self::exec($argv, $env, $this->projectDir, "$dir/$n", $outDir);
        }

        return ['pid' => $pid, 'job' => $job];
    }

    /**
     * The state of the mutant by the run that ended with $waitStatus (not one the caller killed at its deadline, nor one
     * that its alarm ended, which are timeouts): `killed` when the run failed, `escaped` when its tests passed. PHPUnit's
     * own process ended by a signal, after the prepend file ran in it with the mutant active, is what a shared child
     * ended so is: `killed` (a crash), or `error` for a SIGKILL, which the caller did not send (the system's, such as
     * the out-of-memory killer's).
     *
     * @param int $waitStatus the status of PHPUnit's process as pcntl_waitpid() gives it
     * @return 'killed'|'escaped'|'error'
     * @throws \RuntimeException when the run cannot say what the tests did (FallbackResult's tool-error), naming the
     *                           files that hold what PHPUnit printed
     */
    public function finish(FallbackJob $job, int $waitStatus): string
    {
        // The child could not start PHPUnit and killed itself.
        foreach (glob($job->outDir . '/error.*.exec') ?: [] as $file) {
            throw new \RuntimeException('Fallback run: ' . trim((string) @file_get_contents($file)) . " (mutant #{$job->mutant})");
        }
        if (
            pcntl_wifsignaled($waitStatus)
            && $job->mutant > 0
            && (glob($job->outDir . '/started.*') ?: []) !== []
            && (glob($job->outDir . '/error.*') ?: []) === []
        ) {
            return pcntl_wtermsig($waitStatus) === SIGKILL ? 'error' : 'killed';
        }
        $result = FallbackResult::read($job, $waitStatus);

        return match ($result['outcome']) {
            'failed' => 'killed',
            'passed' => 'escaped',
            default => throw new \RuntimeException(sprintf(
                '%1$s (mutant #%2$d; PHPUnit printed to %3$s.stdout and %3$s.stderr)',
                $result['message'],
                $job->mutant,
                $job->outDir,
            )),
        };
    }

    /**
     * Runs in the forked child: a session of its own, the signals the parent may have blocked unblocked, the working
     * directory the project's, then PHPUnit through /bin/sh (see EXEC). Never returns. When it cannot get that far it
     * writes error.<pid>.exec into the run's directory, which finish() reports.
     *
     * @param list<string> $argv
     * @param array<string, string> $env
     */
    private static function exec(array $argv, array $env, string $projectDir, string $output, string $outDir): never
    {
        // The blocked signals and the ignored ones are kept across exec(); the handlers are reset by it.
        pcntl_sigprocmask(SIG_SETMASK, []);
        foreach ([SIGINT, SIGTERM, SIGCHLD, SIGALRM, SIGHUP, SIGQUIT] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }
        $error = null;
        if (posix_setsid() === -1) {
            $error = 'Cannot start a session for a fallback run: ' . posix_strerror(posix_get_last_error());
        } elseif (!@chdir($projectDir)) {
            $error = "Cannot change to the project directory $projectDir for a fallback run.";
        }
        if ($error === null) {
            @pcntl_exec('/bin/sh', ['-c', self::EXEC, 'strain-fallback', "$output.stdout", "$output.stderr", ...$argv], $env);
            $error = 'Cannot start PHPUnit for a fallback run: ' . pcntl_strerror(pcntl_get_last_error());
        }
        @file_put_contents(sprintf('%s/error.%d.exec', $outDir, getmypid()), $error);
        // Not PHP's shutdown: this is a copy of the worker's process.
        posix_kill(getmypid(), SIGKILL);
        exit(2);
    }

    /** Removes $dir and what it holds, never following a link. */
    private static function removeDir(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);

            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        if (!@rmdir($dir)) {
            throw new \RuntimeException("Cannot remove the directory $dir of an earlier mutation run.");
        }
    }
}
