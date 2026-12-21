<?php

declare(strict_types=1);

namespace Strain\Tests\Config;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * Infection collects sources with Symfony Finder: exclude() drops directories by name at any depth
     * (or by a path containing a slash), notPath() drops files whose path relative to the source
     * directory contains the string or matches the delimited regex; dot files are never collected.
     *
     * @param list<string> $excludes
     * @param list<string> $expected relative to src
     */
    #[DataProvider('excludes')]
    public function testExcludesSelectTheFilesInfectionSelects(array $excludes, array $expected): void
    {
        foreach (['Service/LegacyImporter.php', 'Service/Mailer.php', 'Deep/Generated/D.php', 'Entity/User.php', 'Entity/UserRepository.php', '.hidden/H.php', 'Sub/.dot.php'] as $file) {
            @mkdir(dirname($this->dir . '/src/' . $file), 0777, true);
            file_put_contents($this->dir . '/src/' . $file, '<?php');
        }
        file_put_contents($this->dir . '/infection.json5', json_encode(['source' => ['directories' => ['src'], 'excludes' => $excludes]]));

        $files = InfectionConfig::load($this->dir, null)->sourceFiles;

        self::assertSame($expected, array_map(fn (string $f): string => substr($f, strlen($this->dir . '/src/')), $files));
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function excludes(): iterable
    {
        $all = ['A.php', 'Deep/Generated/D.php', 'Entity/User.php', 'Entity/UserRepository.php', 'Generated/C.php', 'Service/LegacyImporter.php', 'Service/Mailer.php', 'Sub/B.php'];
        $without = static fn (string ...$files): array => array_values(array_diff($all, $files));

        yield 'nothing' => [[], $all];
        yield 'a substring of a file path' => [['Legacy'], $without('Service/LegacyImporter.php')];
        yield 'a delimited regex' => [['/Entity\/User\.php$/'], $without('Entity/User.php')];
        yield 'a regex with other delimiters and a modifier' => [['#^entity/#i'], $without('Entity/User.php', 'Entity/UserRepository.php')];
        yield 'a directory name at any depth' => [['Generated'], $without('Generated/C.php', 'Deep/Generated/D.php')];
        yield 'a directory path' => [['Deep/Generated'], $without('Deep/Generated/D.php')];
        yield 'a directory with a trailing slash' => [['Sub/'], $without('Sub/B.php')];
        yield 'a file path' => [['Service/Mailer.php'], $without('Service/Mailer.php')];
        yield 'a glob is a literal string' => [['Ent*', '*.php'], $all];
    }

    public function testInvalidJsonThrows(): void
    {
        file_put_contents($this->dir . '/infection.json5', '{"source": ');

        $this->expectException(InvalidArgumentException::class);
        InfectionConfig::load($this->dir, null);
    }
}
