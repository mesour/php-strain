<?php

declare(strict_types=1);

namespace Strain\Tests\Bench;

use PHPUnit\Framework\TestCase;

/**
 * bench/public/config.php derives the configuration both tools share from a library's own; bench/public/libraries.json
 * pins the libraries.
 */
final class PublicConfigTest extends TestCase
{
    private const PUBLIC = __DIR__ . '/../../bench/public';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/strain-public-config-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testKeepsOnlyWhatBothToolsShare(): void
    {
        $kept = [
            'source' => ['directories' => ['src'], 'excludes' => ['data/']],
            'mutators' => ['@default' => true, 'Plus' => false],
            'phpUnit' => ['configDir' => '.'],
            'bootstrap' => './vendor/autoload.php',
            'testFramework' => 'phpunit',
        ];
        $this->write('infection.json', (string) json_encode($kept + [
            '$schema' => 'schema.json',
            'timeout' => 1000,
            'threads' => 'max',
            'minMsi' => 60,
            'minCoveredMsi' => 65,
            'staticAnalysisTool' => 'phpstan',
            'logs' => ['text' => 'infection.log'],
            'tmpDir' => 'var/cache',
        ]));

        [$code, $out] = $this->derive();

        self::assertSame(0, $code);
        self::assertSame("infection.json\n", $out);
        self::assertEquals($kept + ['tmpDir' => '/work/infection'], $this->derived());
    }

    public function testKeepsEmptyObjects(): void
    {
        $this->write('infection.json5', <<<'JSON5'
            {
                // a comment
                "source": {"directories": ["src"]},
                "mutators": {"@default": true, "Plus": {}},
            }
            JSON5);

        [$code] = $this->derive();

        self::assertSame(0, $code);
        self::assertStringContainsString('"Plus": {}', (string) file_get_contents($this->dir . '/strain-bench.json5'));
    }

    public function testWithoutAConfigurationUsesSrcAndDefaultMutators(): void
    {
        [$code, $out] = $this->derive();

        self::assertSame(0, $code);
        self::assertSame("none\n", $out);
        self::assertSame(
            ['source' => ['directories' => ['src']], 'mutators' => ['@default' => true], 'tmpDir' => '/work/infection'],
            $this->derived(),
        );
    }

    public function testTakesTheFirstNameInfectionWould(): void
    {
        $this->write('infection.json.dist', '{"source": {"directories": ["dist"]}}');
        $this->write('infection.json5', '{"source": {"directories": ["first"]}}');

        [, $out] = $this->derive();

        self::assertSame("infection.json5\n", $out);
        self::assertSame(['directories' => ['first']], $this->derived()['source']);
    }

    public function testRefusesAnInvalidConfiguration(): void
    {
        $this->write('infection.json', '{"source": ');

        [$code, $out] = $this->derive();

        self::assertSame(2, $code);
        self::assertSame('', $out);
        self::assertFileDoesNotExist($this->dir . '/strain-bench.json5');
    }

    public function testEveryLibraryIsPinned(): void
    {
        self::assertFileExists(self::PUBLIC . '/libraries.json');
        $libraries = json_decode((string) file_get_contents(self::PUBLIC . '/libraries.json'), true, 16, JSON_THROW_ON_ERROR);

        self::assertCount(8, $libraries);
        self::assertCount(8, array_unique(array_column($libraries, 'name')));
        foreach ($libraries as $library) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $library['commit'], $library['name']);
            self::assertContains($library['lock'], ['own', 'ours'], $library['name']);
        }
    }

    private function write(string $name, string $content): void
    {
        file_put_contents($this->dir . '/' . $name, $content);
    }

    /** @return array<string, mixed> */
    private function derived(): array
    {
        return json_decode((string) file_get_contents($this->dir . '/strain-bench.json5'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{int, string} exit code and stdout */
    private function derive(): array
    {
        $process = proc_open(
            [PHP_BINARY, self::PUBLIC . '/config.php', $this->dir],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $out];
    }
}
