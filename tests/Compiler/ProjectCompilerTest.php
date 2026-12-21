<?php

declare(strict_types=1);

namespace Strain\Tests\Compiler;

use PHPUnit\Framework\TestCase;
use Strain\Compiler\ProjectCompiler;
use Strain\Compiler\RewriteResult;
use Strain\Compiler\SchemataRewriter;
use Strain\Compiler\SlotRegistry;

final class ProjectCompilerTest extends TestCase
{
    private const A = "<?php\nclass A { public static function f(\$a) { return \$a > 1; } }\n";
    private const B = "<?php\nclass B { public static function g(\$a) { return \$a + 1; } }\n";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/strain-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/src', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testWritesBothVariantsAndManifest(): void
    {
        $files = [$this->source('A.php', self::A), $this->source('B.php', self::B)];
        $result = $this->compiler()->compile($files);

        self::assertSame($files, array_keys($result['files']));
        self::assertSame([], $result['skippedFiles']);
        self::assertNotEmpty($result['mutants']);

        $manifest = json_decode((string) file_get_contents($this->dir . '/cache/manifest.json'), true);
        self::assertSame($files, array_keys($manifest['files']));
        self::assertCount(count($result['mutants']), $manifest['mutants']);
        self::assertSame([], $manifest['skippedFiles']);
        foreach ($manifest['files'] as $variants) {
            foreach (['record', 'mutate'] as $kind) {
                self::assertFileExists($variants[$kind]);
                self::assertStringStartsWith($this->dir . '/cache/', $variants[$kind]);
                exec(PHP_BINARY . ' -l ' . escapeshellarg($variants[$kind]) . ' 2>&1', $out, $code);
                self::assertSame(0, $code);
            }
        }
        // the sources are left alone and the cache is the only thing that grew
        self::assertSame(self::A, file_get_contents($files[0]));
        self::assertSame(['A.php', 'B.php'], $this->listing($this->dir . '/src'));
    }

    public function testUnchangedFileIsServedFromCache(): void
    {
        $a = $this->source('A.php', self::A);
        $b = $this->source('B.php', self::B);
        $first = $this->compiler()->compile([$a, $b]);

        $past = time() - 1000;
        foreach ($first['files'] as $variants) {
            touch($variants['record'], $past);
            touch($variants['mutate'], $past);
        }
        clearstatcache();

        $this->source('B.php', self::B . "// changed\n");
        $second = $this->compiler()->compile([$a, $b]);

        foreach (['record', 'mutate'] as $kind) {
            self::assertSame($past, filemtime($second['files'][$a][$kind]), 'A was recompiled');
            self::assertGreaterThan($past, filemtime($second['files'][$b][$kind]), 'B was not recompiled');
        }
        self::assertSame($this->ids($first['mutants']), $this->ids($second['mutants']));
        self::assertEquals($first['mutants'], $second['mutants']);
    }

    public function testChangingMutatorSettingsInvalidatesCache(): void
    {
        $a = $this->source('A.php', self::A);
        $first = $this->compiler(['@default' => true])->compile([$a]);
        $past = time() - 1000;
        touch($first['files'][$a]['mutate'], $past);
        clearstatcache();

        $same = $this->compiler(['@default' => true])->compile([$a]);
        self::assertSame($past, filemtime($same['files'][$a]['mutate']));

        $other = $this->compiler(['GreaterThan' => true])->compile([$a]);
        self::assertGreaterThan($past, filemtime($other['files'][$a]['mutate']));
        self::assertCount(1, $other['mutants']);
        self::assertSame($this->ids($first['mutants'])[0] >> 16, $other['mutants'][0]->id >> 16, 'slot is kept');
    }

    public function testUnparsableFileIsSkippedAndReported(): void
    {
        $good = $this->source('A.php', self::A);
        $bad = $this->source('Bad.php', "<?php function (");
        $result = $this->compiler()->compile([$bad, $good]);

        self::assertSame([$good], array_keys($result['files']));
        self::assertSame([$bad], array_keys($result['skippedFiles']));
        self::assertNotSame('', $result['skippedFiles'][$bad]);
        $manifest = json_decode((string) file_get_contents($this->dir . '/cache/manifest.json'), true);
        self::assertSame($result['skippedFiles'], $manifest['skippedFiles']);
    }

    public function testVariantThatDoesNotCompileFallsBackToOriginal(): void
    {
        $a = $this->source('A.php', self::A);
        $broken = function (string $path, string $code, array $sites, int $slot): RewriteResult {
            $real = (new SchemataRewriter())->rewrite($path, $code, $sites, $slot);

            return new RewriteResult($real->recordCode, "<?php function (", $real->mutants);
        };
        $result = (new ProjectCompiler($this->dir . '/cache', ['@default' => true], $broken))->compile([$a]);

        self::assertSame([], $result['files']);
        self::assertNotEmpty($result['mutants']);
        foreach ($result['mutants'] as $m) {
            self::assertSame('unsupported', $m->state);
            self::assertSame('rewrite-failed', $m->reason);
        }
        self::assertSame(['meta.json'], $this->listing($this->dir . '/cache/variants/1'));
    }

    public function testSlotsAreNeverReused(): void
    {
        $registry = new SlotRegistry($this->dir . '/cache');
        self::assertSame(1, $registry->slotFor('/a'));
        self::assertSame(2, $registry->slotFor('/b'));
        $again = new SlotRegistry($this->dir . '/cache');
        self::assertSame(1, $again->slotFor('/a'));
        self::assertSame(3, $again->slotFor('/c'));
    }

    public function testCommandLineToolWritesManifest(): void
    {
        $a = $this->source('A.php', self::A);
        file_put_contents($this->dir . '/list.txt', $a . "\n");
        file_put_contents($this->dir . '/settings.json', '{"@default": true}');
        exec(sprintf(
            '%s %s %s %s %s 2>&1',
            PHP_BINARY,
            escapeshellarg(__DIR__ . '/../../bin/strain-compile'),
            escapeshellarg($this->dir . '/cache'),
            escapeshellarg($this->dir . '/list.txt'),
            escapeshellarg($this->dir . '/settings.json'),
        ), $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        $manifest = json_decode((string) file_get_contents($this->dir . '/cache/manifest.json'), true);
        self::assertSame([$a], array_keys($manifest['files']));
    }

    /** @param array<string, mixed> $settings */
    public function testMutantsIgnoredBySourceCodeRegexAreNotGeneratedAndAreCounted(): void
    {
        $code = <<<'PHP'
            <?php
            class B {
                public static function g($a) {
                    $b = $a + 1;
                    return $b + 2;
                }
            }

            PHP;
        $file = $this->source('B.php', $code);
        $settings = ['@default' => false, 'Plus' => true, 'global-ignoreSourceCodeByRegex' => ['return \$b \+ 2;']];

        // The second run is served from the cache.
        foreach ([1, 2] as $run) {
            $result = $this->compiler($settings)->compile([$file]);

            self::assertSame([4], array_map(static fn ($m) => $m->line, $result['mutants']), "run $run");
            self::assertSame(1, $result['ignored'], "run $run");
            $manifest = json_decode((string) file_get_contents($this->dir . '/cache/manifest.json'), true);
            self::assertSame(1, $manifest['ignored']);
            $mutate = (string) file_get_contents($result['files'][$file]['mutate']);
            self::assertSame(1, substr_count($mutate, '\Strain\Runtime\M::$id'));
        }
    }

    /** A manifest or variant that cannot be written must fail the compilation, not leave an old one in place. */
    public function testWritesThatFailThrow(): void
    {
        $file = $this->source('A.php', self::A);
        $variants = $this->compiler()->compile([$file])['files'][$file];

        // A directory where the file must go makes the rename fail, even for root.
        unlink($variants['mutate']);
        mkdir($variants['mutate']);
        unlink($this->dir . '/cache/variants/' . basename(dirname($variants['mutate'])) . '/meta.json');
        $thrown = null;
        try {
            $this->compiler()->compile([$file]);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        self::assertStringContainsString($variants['mutate'], $thrown?->getMessage() ?? 'nothing thrown');
        rmdir($variants['mutate']);

        unlink($this->dir . '/cache/manifest.json');
        mkdir($this->dir . '/cache/manifest.json');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($this->dir . '/cache/manifest.json');
        $this->compiler()->compile([$file]);
    }

    private function compiler(array $settings = ['@default' => true]): ProjectCompiler
    {
        return new ProjectCompiler($this->dir . '/cache', $settings);
    }

    private function source(string $name, string $code): string
    {
        $path = $this->dir . '/src/' . $name;
        file_put_contents($path, $code);

        return $path;
    }

    /**
     * @param list<\Strain\Compiler\MutantRecord> $mutants
     * @return list<int>
     */
    private function ids(array $mutants): array
    {
        return array_map(fn ($m) => $m->id, $mutants);
    }

    /** @return list<string> */
    private function listing(string $dir): array
    {
        return array_values(array_diff(scandir($dir), ['.', '..']));
    }
}
