<?php

declare(strict_types=1);

namespace Strain\Tests\Config;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Strain\Config\InfectionConfig;

final class InfectionConfigTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/strain-config-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/src/Sub', 0777, true);
        mkdir($this->dir . '/src/Generated', 0777, true);
        foreach (['src/A.php', 'src/Sub/B.php', 'src/Generated/C.php', 'src/readme.txt'] as $file) {
            file_put_contents($this->dir . '/' . $file, '<?php');
        }
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->dir);
    }

    public function testLoadsJson5WithCommentsAndTrailingCommaAndAppliesExcludes(): void
    {
        file_put_contents($this->dir . '/infection.json5', <<<'JSON'
            {
                // a comment
                "source": {"directories": ["src"], "excludes": ["Generated"],},
                "timeout": 3,
                "threads": "max",
                "minMsi": 80,
                "minCoveredMsi": 90.5,
                "logs": {"json": "build/infection.json"},
                "tmpDir": "var/tmp",
                "mutators": {"@default": true, "Plus": false},
            }
            JSON);

        $config = InfectionConfig::load($this->dir, null);

        self::assertSame([$this->dir . '/src/A.php', $this->dir . '/src/Sub/B.php'], $config->sourceFiles);
        self::assertSame(3.0, $config->timeout);
        self::assertSame('max', $config->threads);
        self::assertSame(80.0, $config->minMsi);
        self::assertSame(90.5, $config->minCoveredMsi);
        self::assertSame($this->dir . '/build/infection.json', $config->jsonLogPath);
        self::assertSame($this->dir . '/var/tmp', $config->tmpDir);
        self::assertSame(['@default' => true, 'Plus' => false], $config->mutators);
        self::assertSame([], $config->warnings);
    }

    public function testDefaults(): void
    {
        file_put_contents($this->dir . '/infection.json', '{"source": {"directories": ["src"]}}');
        file_put_contents($this->dir . '/phpunit.xml.dist', '<phpunit/>');

        $config = InfectionConfig::load($this->dir, null);

        self::assertSame(['@default' => true], $config->mutators);
        self::assertSame(10.0, $config->timeout);
        self::assertSame(1, $config->threads);
        self::assertNull($config->minMsi);
        self::assertNull($config->minCoveredMsi);
        self::assertNull($config->jsonLogPath);
        self::assertSame($this->dir . '/phpunit.xml.dist', $config->phpunitXml);
        self::assertSame(sys_get_temp_dir() . '/strain/' . sha1($this->dir), $config->tmpDir);
        self::assertCount(3, $config->sourceFiles);
    }

    public function testUnknownKeyIsAWarningNotAnException(): void
    {
        file_put_contents($this->dir . '/infection.json5', '{"source": {"directories": ["src"]}, "bootstrap": "x.php", "logs": {"text": "a"}}');

        $config = InfectionConfig::load($this->dir, null);

        self::assertCount(2, $config->warnings);
        self::assertStringContainsString('bootstrap', $config->warnings[0]);
        self::assertStringContainsString('logs.text', $config->warnings[1]);
    }

    public function testMissingFileThrowsWithTheTriedPaths(): void
    {
        try {
            InfectionConfig::load($this->dir, null);
            self::fail('expected an exception');
        } catch (InvalidArgumentException $e) {
            foreach (['infection.json5', 'infection.json5.dist', 'infection.json', 'infection.json.dist'] as $name) {
                self::assertStringContainsString($this->dir . '/' . $name, $e->getMessage());
            }
        }
    }

    public function testExplicitPathMakesItsDirectoryTheBase(): void
    {
        mkdir($this->dir . '/conf');
        file_put_contents($this->dir . '/conf/my.json5', '{"source": {"directories": ["../src"], "excludes": ["Sub", "Generated"]}}');

        $config = InfectionConfig::load('/nonexistent', $this->dir . '/conf/my.json5');

        self::assertSame([$this->dir . '/src/A.php'], $config->sourceFiles);
        self::assertSame($this->dir . '/conf', $config->projectDir);
        unlink($this->dir . '/conf/my.json5');
        rmdir($this->dir . '/conf');
    }

    public function testInvalidJsonThrows(): void
    {
        file_put_contents($this->dir . '/infection.json5', '{"source": ');

        $this->expectException(InvalidArgumentException::class);
        InfectionConfig::load($this->dir, null);
    }
}
