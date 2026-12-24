<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use Strain\Tests\Support\FixturePhpunit;

/**
 * The fallback recording: bin/strain-worker record runs the tests the shared process cannot run (process isolation,
 * #[Repeat]/#[Retry] on PHPUnit 13) through the project's own PHPUnit, one process per test (or per class), and merges
 * them into recording.json, next to the tests the shared process recorded. The fixtures of tests-fallback/record/ come
 * twice, with process isolation and without, so a fallback entry can be compared with what the shared process records
 * for the same test.
 */
final class FallbackRecordTest extends TestCase
{
    private const RECORD = 'Fixture\TestsFallbackRecord\RecordTest';
    private const MIXED = 'Fixture\TestsFallbackRecord\MixedTest';
    private const SUBJECT = 'src-fallback/Subject.php';

    private string $tmp = '';

    /** @var list<array<string, mixed>> */
    private array $mutants = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/strain-fallback-record-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
        file_put_contents($this->tmp . '/sources.txt', self::project() . '/' . self::SUBJECT . "\n");
        file_put_contents($this->tmp . '/settings.json', '{"@default": true}');
        [$code, $out, $err] = self::php([
            self::root() . '/bin/strain-compile', $this->tmp . '/cache', $this->tmp . '/sources.txt', $this->tmp . '/settings.json',
        ]);
        self::assertSame(0, $code, "compile failed:\n$out\n$err");
        $this->mutants = json_decode((string) file_get_contents($this->tmp . '/cache/manifest.json'), true)['mutants'];
    }

    protected function tearDown(): void
    {
        self::removeDir($this->tmp);
    }

    /**
     * Each fallback test gets the points and probes the same test gets in the shared process (the twin fixture without
     * process isolation), under the same id, data sets included, and its time includes the start of its process. The
     * shared tests of a class with fallback tests are recorded by the shared process as before.
     */
    public function testAFallbackTestRecordsWhatItsTwinRecordsInTheSharedProcess(): void
    {
        $recording = $this->record('phpunit.fallback-record.xml', ['--jobs=3']);
        $twin = $this->record('phpunit.fallback-record-twin.xml');

        $ids = array_keys($recording['tests']);
        sort($ids);
        $twinIds = array_keys($twin['tests']);
        sort($twinIds);
        self::assertSame($twinIds, $ids);
        self::assertContains(self::RECORD . '::testMax with data set #0', $ids);
        self::assertContains(self::RECORD . '::testMax with data set "second is larger"', $ids);

        $isolated = [
            self::RECORD . '::testAdd', self::RECORD . '::testMax with data set #0',
            self::RECORD . '::testMax with data set "second is larger"', self::RECORD . '::testDouble', self::MIXED . '::testAddAlone',
        ];
        foreach ($isolated as $id) {
            $test = $recording['tests'][$id];
            self::assertSame('process isolation', $test['fallback'] ?? null, $id);
            self::assertSame($twin['tests'][$id]['class'], $test['class'], $id);
            self::assertNotSame([], $test['points'], $id);
            self::assertSame($twin['tests'][$id]['points'], $test['points'], $id);
            self::assertSame($twin['tests'][$id]['probes'], $test['probes'], $id);
            self::assertSame([], $test['depends'], $id);
            // A PHP process and PHPUnit's start take far longer than the test itself.
            self::assertGreaterThan(5.0, $test['ms'], $id);
        }

        // MixedTest::testMax runs in the shared process, as in the twin.
        $shared = $recording['tests'][self::MIXED . '::testMax'];
        self::assertArrayNotHasKey('fallback', $shared);
        self::assertSame($twin['tests'][self::MIXED . '::testMax']['points'], $shared['points']);
        self::assertSame($twin['outsidePoints'], $recording['outsidePoints']);
        self::assertArrayHasKey(self::MIXED, $recording['classes']);
        self::assertArrayHasKey(self::RECORD, $recording['classes']);
        self::assertArrayNotHasKey('excluded', $recording);
        // A recording without fallback tests keeps the shared process's, for tests the mutation phase moves there.
        self::assertArrayHasKey('outsideProbes', $twin);
        self::assertArrayHasKey('outsideProbes', $recording);
    }

    /**
     * A test that depends on a fallback test runs in the fallback run too, and a fallback test runs together with the
     * tests it depends on, in one process: what that process reaches counts for the test.
     */
    public function testAFallbackTestRunsWithTheTestsItDependsOn(): void
    {
        $recording = $this->record('phpunit.fallback-record.xml');
        $twin = $this->record('phpunit.fallback-record-twin.xml');
        $points = static fn (string ...$ids): array => self::union(...array_map(static fn (string $id): array => $twin['tests'][$id]['points'], $ids));

        $afterAdd = $recording['tests'][self::MIXED . '::testDoubleAfterAdd'];
        self::assertSame('depends on a fallback test', $afterAdd['fallback'] ?? null);
        self::assertSame([self::MIXED . '::testAddAlone'], $afterAdd['depends']);
        self::assertSame($points(self::MIXED . '::testDoubleAfterAdd', self::MIXED . '::testAddAlone'), $afterAdd['points']);

        $afterMax = $recording['tests'][self::MIXED . '::testDoubleAfterMax'];
        self::assertSame('process isolation', $afterMax['fallback'] ?? null);
        self::assertSame([self::MIXED . '::testMax'], $afterMax['depends']);
        self::assertSame($points(self::MIXED . '::testDoubleAfterMax', self::MIXED . '::testMax'), $afterMax['points']);
    }

    /**
     * Recorded per class, every fallback test of a class gets what the class's one process reached, and the class's time
     * split evenly.
     */
    public function testRecordedPerClassEveryFallbackTestOfTheClassGetsWhatTheClassReached(): void
    {
        $recording = $this->record('phpunit.fallback-record.xml', ['--fallback-record=class']);
        $twin = $this->record('phpunit.fallback-record-twin.xml');

        $classes = [
            self::RECORD => [
                [self::RECORD . '::testAdd', self::RECORD . '::testMax with data set #0', self::RECORD . '::testMax with data set "second is larger"', self::RECORD . '::testDouble'],
                [],
            ],
            // testDoubleAfterMax runs with testMax, which it depends on.
            self::MIXED => [[self::MIXED . '::testAddAlone', self::MIXED . '::testDoubleAfterAdd', self::MIXED . '::testDoubleAfterMax'], [self::MIXED . '::testMax']],
        ];
        foreach ($classes as $class => [$ids, $alsoRan]) {
            $points = self::union(...array_map(static fn (string $id): array => $twin['tests'][$id]['points'], [...$ids, ...$alsoRan]));
            $probes = self::union(...array_map(static fn (string $id): array => $twin['tests'][$id]['probes'], [...$ids, ...$alsoRan]));
            $ms = $recording['tests'][$ids[0]]['ms'];
            self::assertGreaterThan(5.0 / count($ids), $ms, $class);
            foreach ($ids as $id) {
                $test = $recording['tests'][$id];
                self::assertArrayHasKey('fallback', $test, $id);
                self::assertSame($points, $test['points'], $id);
                self::assertSame($probes, $test['probes'], $id);
                self::assertSame($ms, $test['ms'], $id);
            }
        }
        self::assertArrayNotHasKey('fallback', $recording['tests'][self::MIXED . '::testMax']);
    }

    /**
     * What a fallback test's process reaches outside of any test (the bootstrap, data providers) counts for the test,
     * as that process ran only for it; the outside points of the recording stay those of the shared process.
     */
    public function testWhatAFallbackProcessReachesOutsideOfTestsCountsForItsTest(): void
    {
        $boot = $this->idsOnLine('return $n - 1;');
        $provide = $this->idsOnLine('return $n + 10;');
        $add = $this->idsOnLine('return $a + $b;');
        $max = $this->idsOnLine('if ($a > $b) {');
        foreach ([[], ['--fallback-record=class']] as $options) {
            $recording = $this->record('phpunit.fallback-outside.xml', $options);

            self::assertSame(self::union($boot, $provide), $recording['outsidePoints']);
            // The probes a PHPUnit process that runs no test hits, left out of what fallback tests hit (MutationPlan).
            $probes = $this->probesOf(self::union($boot, $provide));
            self::assertSame($probes, array_values(array_intersect($recording['outsideProbes'] ?? [], $probes)));
            self::assertNotContains($this->probesOf($add)[0], $recording['outsideProbes']);
            $isolated = $recording['tests']['Fixture\TestsFallbackOutside\OutsideTest::testIsolated with data set #0'];
            self::assertSame('process isolation', $isolated['fallback'] ?? null);
            self::assertSame(self::union($boot, $provide, $add), $isolated['points']);
            $shared = $recording['tests']['Fixture\TestsFallbackOutside\OutsideTest::testShared']['points'];
            self::assertSame($max, array_values(array_intersect($shared, $max)));
            self::assertSame([], array_values(array_intersect($shared, self::union($boot, $provide, $add))));
        }
    }

    /**
     * With --fallback-all every test is recorded in the fallback run, a shared one with that reason and a fallback one
     * with its own, under the same ids. No test runs in the shared process, so the outside points come from one PHPUnit
     * process that lists the tests (--list-tests): it runs the bootstrap and the data providers and no test, and reaches
     * what the shared process reaches outside of tests.
     */
    public function testWithFallbackAllEveryTestIsRecordedInTheFallbackRun(): void
    {
        $recording = $this->record('phpunit.fallback-record.xml');
        $all = $this->record('phpunit.fallback-record.xml', ['--fallback-all', '--jobs=3']);

        $ids = array_keys($recording['tests']);
        sort($ids);
        $allIds = array_keys($all['tests']);
        sort($allIds);
        self::assertSame($ids, $allIds);
        foreach ($all['tests'] as $id => $test) {
            self::assertSame($recording['tests'][$id]['fallback'] ?? '--fallback-all', $test['fallback'] ?? null, $id);
            self::assertSame($recording['tests'][$id]['depends'], $test['depends'], $id);
        }
        self::assertSame($recording['tests'][self::MIXED . '::testMax']['points'], $all['tests'][self::MIXED . '::testMax']['points']);
        self::assertSame([], $all['outsidePoints']);
        self::assertDirectoryExists($this->tmp . '/cache/fallback/list');

        $boot = $this->idsOnLine('return $n - 1;');
        $provide = $this->idsOnLine('return $n + 10;');
        $outside = $this->record('phpunit.fallback-outside.xml', ['--fallback-all']);
        self::assertSame(self::union($boot, $provide), $outside['outsidePoints']);
        self::assertSame('--fallback-all', $outside['tests']['Fixture\TestsFallbackOutside\OutsideTest::testShared']['fallback'] ?? null);
        self::assertSame('process isolation', $outside['tests']['Fixture\TestsFallbackOutside\OutsideTest::testIsolated with data set #0']['fallback'] ?? null);
    }

    /** A fallback test that fails with no mutant fails the baseline (exit 2), named, as a shared one does. */
    public function testAFallbackTestThatFailsWithNoMutantFailsTheBaseline(): void
    {
        [$code, $out, $err] = $this->worker('phpunit.fallback-fails.xml');

        self::assertSame(2, $code, "$out\n$err");
        self::assertSame('', $out);
        self::assertStringStartsWith("Baseline tests failed:\n", $err);
        self::assertStringContainsString('Fixture\TestsFallbackFails\FailsTest::testFailsAlone', $err);
        self::assertStringNotContainsString('testPasses', $err);
        self::assertFileDoesNotExist($this->tmp . '/cache/recording.json');
    }

    /**
     * A risky fallback test (no assertion) and one that triggers a warning fail the baseline when the configuration
     * leaves failOnRisky and failOnWarning out, as Infection adds them and the shared process follows it; with the
     * configuration setting them to false, both are recorded as passing, as in the shared process.
     */
    public function testRiskyTestsAndWarningsFailAFallbackRunAsTheyFailTheSharedOne(): void
    {
        [$code, $out, $err] = $this->worker('phpunit.fallback-risky.xml');

        self::assertSame(2, $code, "$out\n$err");
        self::assertStringStartsWith("Baseline tests failed:\n", $err);
        // Each names where its PHPUnit printed what made the run fail.
        foreach (['testAssertsNothing', 'testWarns'] as $test) {
            self::assertMatchesRegularExpression(
                '~^  Fixture\\\\TestsFallbackRisky\\\\RiskyTest::' . $test . ' \(in a separate PHPUnit process: PHPUnit exited 1 with every'
                . ' selected test passing in its JUnit log: an issue PHPUnit fails the run on \(see its output\)\. PHPUnit printed to'
                . ' (\S+)/(\d+)\.stdout and \1/\2\.stderr\.\)$~m',
                $err,
            );
            preg_match('~RiskyTest::' . $test . ' .* PHPUnit printed to (\S+)\.stdout and~', $err, $m);
            self::assertFileExists($m[1] . '.stdout');
            self::assertFileExists($m[1] . '.stderr');
        }
        self::assertStringNotContainsString('testPasses', $err);
        self::assertFileDoesNotExist($this->tmp . '/cache/recording.json');

        $recording = $this->record('phpunit.fallback-risky-allowed.xml');
        self::assertSame('process isolation', $recording['tests']['Fixture\TestsFallbackRisky\RiskyTest::testAssertsNothing']['fallback']);
        self::assertSame('process isolation', $recording['tests']['Fixture\TestsFallbackRisky\RiskyTest::testWarns']['fallback']);
        self::assertArrayNotHasKey('fallback', $recording['tests']['Fixture\TestsFallbackRisky\RiskyTest::testPasses']);
    }

    /**
     * A PHPT test takes no part in mutation testing: PHPUnit starts its process with -d auto_prepend_file= (see
     * FallbackRunTest), so it cannot see a mutant. The recording names it with the reason, and a mutant only it reaches
     * is uncovered; the PHPUnit test next to it is recorded and mutated as usual.
     */
    public function testAPhptTestIsExcludedAndAMutantOnlyItReachesIsUncovered(): void
    {
        $recording = $this->record('phpunit.fallback-phpt.xml');

        self::assertSame(
            [self::project() . '/tests-fallback/phpt/triple.phpt' => 'PHPT: runs in a process that cannot see mutants'],
            $recording['excluded'] ?? null,
        );
        self::assertSame(['Fixture\TestsFallbackPhpt\AddTest::testAdd'], array_keys($recording['tests']));

        [$code, $out, $err] = $this->worker('phpunit.fallback-phpt.xml', ['--jobs=2', '--no-progress'], 'mutate');
        self::assertSame(0, $code, "$out\n$err");
        $results = json_decode((string) file_get_contents($this->tmp . '/cache/results.json'), true);
        $triple = $this->idsOnLine('return $n * 3;');
        self::assertNotSame([], $triple);
        foreach ($triple as $id) {
            self::assertSame('uncovered', $results[$id], "mutant $id");
        }
        self::assertSame('killed', $results[$this->mutantOn('return $a + $b;', 'Plus')]);
    }

    /**
     * #[Repeat] and #[Retry] (PHPUnit 13) make PHPUnit run a test more than once and decide by all its runs: such a test
     * is recorded in the fallback run, once per data set; the other tests of its class run in the shared process. Older
     * majors ignore the attributes and run the test once in the shared process (where the retried test fails).
     */
    public function testRepeatedAndRetriedTestsAreRecordedInTheFallbackRunWherePhpunitHasThem(): void
    {
        $repeat = 'Fixture\TestsRepeat\RepeatTest';
        $retry = 'Fixture\TestsRetry\RetryTest';
        $provider = 'Fixture\TestsRepeatProvider\RepeatProviderTest';
        $reasons = static fn (array $recording): array => array_map(static fn (array $test): ?string => $test['fallback'] ?? null, $recording['tests']);

        $repeated = $this->record('phpunit.repeat.xml');
        $provided = $this->record('phpunit.repeat-provider.xml');
        [$code, $out, $err] = $this->worker('phpunit.retry.xml');

        if (FixturePhpunit::major() >= 13) {
            self::assertSame(["$repeat::testOnce" => null, "$repeat::testRepeated" => '#[Repeat]'], $reasons($repeated));
            self::assertSame(
                [
                    "$provider::testRepeated with data set \"one\"" => '#[Repeat]',
                    "$provider::testRepeated with data set \"two\"" => '#[Repeat]',
                    "$provider::testRetried with data set \"one\"" => '#[Retry]',
                    "$provider::testRetried with data set \"two\"" => '#[Retry]',
                ],
                $reasons($provided),
            );
            self::assertSame(0, $code, "$out\n$err");
            self::assertSame(["$retry::testPassesOnTheSecondAttempt" => '#[Retry]'], $reasons($this->recording()));
        } else {
            self::assertSame(["$repeat::testRepeated" => null, "$repeat::testOnce" => null], $reasons($repeated));
            self::assertSame([null, null, null, null], array_values($reasons($provided)));
            self::assertSame(2, $code, "$out\n$err");
            self::assertStringContainsString("$retry::testPassesOnTheSecondAttempt", $err);
        }
    }

    /**
     * @param list<string> $options
     * @return array<string, mixed> recording.json
     */
    private function record(string $config, array $options = []): array
    {
        [$code, $out, $err] = $this->worker($config, $options);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        self::assertSame('', $out . $err);

        return $this->recording();
    }

    /** @return array<string, mixed> */
    private function recording(): array
    {
        return json_decode((string) file_get_contents($this->tmp . '/cache/recording.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $options
     * @return array{int, string, string}
     */
    private function worker(string $config, array $options = [], string $mode = 'record'): array
    {
        return self::php(
            [self::root() . '/bin/strain-worker', $mode, self::project(), $config, $this->tmp . '/cache', ...$options],
            ['-d', 'opcache.enable_cli=0'],
        );
    }

    /** @return list<int> the mutants (state ok) on the line of src-fallback/Subject.php containing $needle */
    /**
     * @param list<int> $ids mutants
     * @return list<int> their probes, ascending, each once
     */
    private function probesOf(array $ids): array
    {
        $probes = [];
        foreach ($this->mutants as $mutant) {
            if (in_array($mutant['id'], $ids, true) && $mutant['probe'] !== 0) {
                $probes[$mutant['probe']] = true;
            }
        }
        $probes = array_keys($probes);
        sort($probes);

        return $probes;
    }

    private function idsOnLine(string $needle): array
    {
        $line = null;
        foreach (file(self::project() . '/' . self::SUBJECT) as $i => $text) {
            if (str_contains($text, $needle)) {
                $line = $i + 1;
            }
        }
        self::assertNotNull($line, "no line containing $needle");
        $ids = [];
        foreach ($this->mutants as $mutant) {
            if ($mutant['line'] === $line && $mutant['state'] === 'ok') {
                $ids[] = $mutant['id'];
            }
        }
        self::assertNotSame([], $ids, "no mutant on the line containing $needle");

        return $ids;
    }

    private function mutantOn(string $needle, string $mutator): int
    {
        foreach ($this->idsOnLine($needle) as $id) {
            foreach ($this->mutants as $mutant) {
                if ($mutant['id'] === $id && $mutant['mutator'] === $mutator) {
                    return $id;
                }
            }
        }
        self::fail("no $mutator mutant on the line containing $needle");
    }

    /**
     * @param list<int> ...$lists
     * @return list<int> ascending
     */
    private static function union(array ...$lists): array
    {
        $all = array_values(array_unique(array_merge(...$lists)));
        sort($all);

        return $all;
    }

    private static function project(): string
    {
        return self::root() . '/tests/fixtures/project';
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param list<string> $args script and its arguments
     * @param list<string> $phpArgs
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private static function php(array $args, array $phpArgs = []): array
    {
        $process = proc_open([PHP_BINARY, ...$phpArgs, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), (string) $out, (string) $err];
    }

    private static function removeDir(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }
}
