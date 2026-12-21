<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use Strain\Runtime\RecordRun;

/**
 * Compiles the fixture project into a temporary cache and runs bin/strain-worker over it,
 * so the whole chain compiler -> interceptor -> adapter -> recording is exercised in a fresh process.
 */
final class RecordRunTest extends TestCase
{
    private const CALC = 'Fixture\Tests\CalcTest';

    private string $cache = '';

    /** @var list<array<string, mixed>> */
    private array $mutants = [];

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/strain-record-' . bin2hex(random_bytes(4));
        mkdir($this->cache);
        $root = self::root();
        file_put_contents($this->cache . '/sources.txt', $root . '/tests/fixtures/project/src/Calc.php' . "\n");
        file_put_contents($this->cache . '/settings.json', '{"@default": true}');

        [$code, $out, $err] = self::php([
            $root . '/bin/strain-compile', $this->cache . '/cache', $this->cache . '/sources.txt', $this->cache . '/settings.json',
        ]);
        self::assertSame(0, $code, "compile failed:\n$out\n$err");
        $this->mutants = json_decode((string) file_get_contents($this->cache . '/cache/manifest.json'), true)['mutants'];
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->cache);
    }

    public function testRecordsPointsProbesAndDurationsPerTest(): void
    {
        $recording = $this->record('phpunit.xml');

        $test = $recording['tests'][self::CALC . '::testAdd'];
        self::assertSame(self::CALC, $test['class']);
        self::assertGreaterThan(0, $test['ms']);
        self::assertSame($this->idsOnLine('return $a + $b;'), $test['points']);
        self::assertNotSame([], $test['points']);
        self::assertNotSame([], $test['probes']);

        // A test that never reaches Calc records nothing, and dependencies are carried over.
        $consumer = $recording['tests']['Fixture\Tests\DependsTest::testConsumer'];
        self::assertSame([], $consumer['points']);
        self::assertSame(['Fixture\Tests\DependsTest::testProducer'], $consumer['depends']);
    }

    public function testShortCircuitedExpressionIsProbeHitButNotPointHit(): void
    {
        $recording = $this->record('phpunit.xml');
        $test = $recording['tests'][self::CALC . '::testBothIsFalseWhenFirstIsFalse'];

        $skipped = array_values(array_filter(
            $this->mutantsOnLine('return $a && ($b === true);'),
            static fn (array $m): bool => str_starts_with($m['mutator'], 'Identical'),
        ));
        self::assertNotSame([], $skipped, 'the fixture must have mutants on the short-circuited operand');
        foreach ($skipped as $m) {
            self::assertContains($m['probe'], $test['probes'], $m['mutator']);
            self::assertNotContains($m['id'], $test['points'], $m['mutator']);
        }

        $evaluated = array_values(array_filter(
            $this->mutantsOnLine('return $a && ($b === true);'),
            static fn (array $m): bool => $m['mutator'] === 'LogicalAnd',
        ));
        self::assertNotSame([], $evaluated);
        self::assertContains($evaluated[0]['id'], $test['points']);
    }

    public function testPointsReachedOnlyOutsideTestsAreReportedSeparately(): void
    {
        $recording = $this->record('phpunit.xml');

        $outside = $this->idsOnLine('return $a * 2;');
        self::assertNotSame([], $outside);
        self::assertSame($outside, array_values(array_intersect($recording['outsidePoints'], $outside)));
        foreach ($recording['tests'] as $id => $test) {
            self::assertSame([], array_intersect($outside, $test['points']), $id);
        }
        // Points that tests reach are not outside points.
        self::assertSame([], array_intersect($recording['outsidePoints'], $recording['tests'][self::CALC . '::testAdd']['points']));
    }

    public function testFailingBaselineExitsWithCode2AndNamesTheTests(): void
    {
        [$code, , $err] = $this->worker('phpunit.outcomes.xml');

        self::assertSame(2, $code);
        self::assertStringContainsString('OutcomesTest::testFails', $err);
        self::assertStringContainsString('OutcomesTest::testThrows', $err);
        self::assertStringContainsString('OutcomesTest::testTriggersWarning', $err);
        self::assertStringNotContainsString('OutcomesTest::testPasses', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/recording.json');
    }

    public function testMissingExtensionsAreDetected(): void
    {
        self::assertSame([], RecordRun::missingExtensions(['Core', 'pcntl', 'POSIX']));
        self::assertSame(['pcntl'], RecordRun::missingExtensions(['Core', 'posix']));
        self::assertSame(['pcntl', 'posix'], RecordRun::missingExtensions([]));
    }

    public function testWorkerRefusesToRunWithOpcacheEnabledForCli(): void
    {
        if (!extension_loaded('Zend OPcache')) {
            self::markTestSkipped('opcache is not loaded');
        }

        [$code, , $err] = self::php(
            [self::root() . '/bin/strain-worker', 'record', self::root() . '/tests/fixtures/project', 'phpunit.xml', $this->cache . '/cache'],
            ['-d', 'opcache.enable_cli=1'],
        );

        self::assertSame(3, $code);
        self::assertStringContainsString('opcache.enable_cli=0', $err);
    }

    /** @return array{tests: array<string, array<string, mixed>>, outsidePoints: list<int>} */
    private function record(string $config): array
    {
        [$code, $out, $err] = $this->worker($config);
        self::assertSame(0, $code, "worker failed:\n$out\n$err");
        self::assertSame('', $out);
        self::assertSame('', $err);

        return json_decode((string) file_get_contents($this->cache . '/cache/recording.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array{int, string, string} */
    private function worker(string $config): array
    {
        return self::php([
            self::root() . '/bin/strain-worker', 'record', self::root() . '/tests/fixtures/project', $config, $this->cache . '/cache',
        ], ['-d', 'opcache.enable_cli=0']);
    }

    /** @return list<array<string, mixed>> */
    private function mutantsOnLine(string $needle): array
    {
        $lines = file(self::root() . '/tests/fixtures/project/src/Calc.php');
        foreach ($lines as $i => $text) {
            if (str_contains($text, $needle)) {
                return array_values(array_filter($this->mutants, static fn (array $m): bool => $m['line'] === $i + 1 && $m['state'] === 'ok'));
            }
        }
        self::fail("no line containing $needle");
    }

    /** @return list<int> */
    private function idsOnLine(string $needle): array
    {
        return array_map(static fn (array $m): int => $m['id'], $this->mutantsOnLine($needle));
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

    private function removeDir(string $dir): void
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
