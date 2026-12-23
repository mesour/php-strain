<?php

declare(strict_types=1);

namespace Strain\Tests\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Installs this checkout with Composer into a temporary project, as a user would from Packagist, and runs
 * `vendor/bin/strain` there. The checkout comes from a `path` repository with `"symlink": false`, so Composer copies
 * what a dist archive would hold (the .gitattributes export-ignore set applies). The project installs its own PHPUnit
 * and never sees the fixture vendors. Composer's downloads are cached in .phpunit.cache/composer; a test is skipped
 * only when Composer's output says the network is unreachable, any other Composer failure fails it.
 */
#[Group('install')]
final class InstalledPackageTest extends TestCase
{
    /** Composer's words for a missing network (curl and stream errors, its own offline hint). */
    private const OFFLINE = '/probably indicates you are offline|Could not resolve host|curl error (6|7|28) while downloading'
        . '|php_network_getaddresses|Network is unreachable|failed to open stream: Connection refused/i';

    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/strain-install-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        self::removeDir($this->tmp);
    }

    /** @return array<string, array{string, string}> PHPUnit major => its constraint and the lowest PHP it installs on */
    public static function phpunitMajors(): array
    {
        return [
            'PHPUnit 10.5' => ['^10.5', '8.1.0'],
            'PHPUnit 11.5' => ['^11.5', '8.2.0'],
            'PHPUnit 12' => ['^12.0', '8.3.0'],
            'PHPUnit 13.5' => ['^13.5', '8.4.1'],
        ];
    }

    #[DataProvider('phpunitMajors')]
    public function testRunsFromAProjectsVendorBin(string $phpunit, string $minimumPhp): void
    {
        if (version_compare(PHP_VERSION, $minimumPhp, '<')) {
            self::markTestSkipped("phpunit/phpunit $phpunit needs PHP $minimumPhp, this is PHP " . PHP_VERSION);
        }
        $project = $this->tmp . '/project';
        $this->createProject($project, ['phpunit/phpunit' => $phpunit]);
        $this->composer($project, ['install']);

        // Only what a dist archive holds was copied: no vendor/, tests/ or development files of the checkout.
        $package = $project . '/vendor/mesour/php-strain';
        self::assertSame(['CHANGELOG.md', 'LICENSE', 'README.md', 'bin', 'composer.json', 'src'], array_values(array_diff(scandir($package), ['.', '..'])));
        self::assertSame(['strain', 'strain-compile', 'strain-worker'], array_values(array_diff(scandir($package . '/bin'), ['.', '..'])));
        $installed = require $project . '/vendor/composer/installed.php';
        $major = (int) ltrim($phpunit, '^');
        self::assertStringStartsWith($major . '.', $installed['versions']['phpunit/phpunit']['pretty_version']);

        [$code, $out, $err] = self::exec([PHP_BINARY, 'vendor/bin/strain', '--threads=2', '--no-progress'], $project);

        self::assertSame(0, $code, "vendor/bin/strain exited $code:\n$out\n$err");
        self::assertMatchesRegularExpression('/^  ([1-9]\d*) killed, /m', $out, $out);
        // The work directory is the configured one: nothing lands in the package or the project.
        self::assertDirectoryExists($this->tmp . '/work/cache');
        self::assertSame(['CHANGELOG.md', 'LICENSE', 'README.md', 'bin', 'composer.json', 'src'], array_values(array_diff(scandir($package), ['.', '..'])), 'the run wrote into the package');
        self::assertSame(
            ['composer.json', 'composer.lock', 'infection.json5', 'phpunit.xml', 'src', 'tests', 'vendor'],
            array_values(array_diff(scandir($project), ['.', '..'])),
            'the run wrote into the project',
        );
    }

    /**
     * A symlinked `path` install (Composer's default for a path repository) of a checkout with no vendor/ of its own: PHP
     * resolves the scripts' directory through the symlink to the checkout, from which the compile step is started, so it
     * gets the autoloader bin/strain loaded (the project's) instead of looking for one next to the checkout.
     */
    public function testRunsFromASymlinkedPathInstallOfACheckoutWithoutVendor(): void
    {
        if (version_compare(PHP_VERSION, '8.2.0', '<')) {
            self::markTestSkipped('phpunit/phpunit ^11.5 needs PHP 8.2');
        }
        // What a clone holds before its own composer install: the package's files, no vendor/.
        $checkout = $this->tmp . '/checkout';
        foreach (['bin/strain', 'bin/strain-compile', 'bin/strain-worker', 'src', 'composer.json', 'LICENSE', 'README.md', 'CHANGELOG.md'] as $entry) {
            self::copy(self::root() . '/' . $entry, $checkout . '/' . $entry);
        }
        $project = $this->tmp . '/project';
        $this->createProject($project, ['phpunit/phpunit' => '^11.5'], [
            'type' => 'path',
            'url' => $checkout,
            'options' => ['symlink' => true, 'versions' => ['mesour/php-strain' => 'dev-main']],
        ]);
        $this->composer($project, ['install']);
        self::assertTrue(is_link($project . '/vendor/mesour/php-strain'), 'Composer did not symlink the package');
        self::assertDirectoryDoesNotExist($checkout . '/vendor');

        [$code, $out, $err] = self::exec([PHP_BINARY, 'vendor/bin/strain', '--threads=2', '--no-progress'], $project);

        self::assertSame(0, $code, "vendor/bin/strain exited $code:\n$out\n$err");
        self::assertMatchesRegularExpression('/^  ([1-9]\d*) killed, /m', $out, $out);
    }

    /** A project that requires a nikic/php-parser the tool cannot run with is refused by Composer, not at run time. */
    public function testAnUnsatisfiableRequirementFailsInComposer(): void
    {
        $project = $this->tmp . '/project';
        $this->createProject($project, ['phpunit/phpunit' => '^11.5', 'nikic/php-parser' => '^4.18']);

        [$code, $output] = $this->composer($project, ['update', '--dry-run'], expectSuccess: false);

        self::assertNotSame(0, $code, $output);
        self::assertStringContainsString('Your requirements could not be resolved', $output);
        self::assertMatchesRegularExpression('~mesour/php-strain \S+ requires nikic/php-parser \^5\.7~', $output);
        self::assertDirectoryDoesNotExist($project . '/vendor');
    }

    /**
     * A project with one class, one test, its phpunit.xml and infection.json5; the tool comes from this checkout.
     *
     * @param array<string, string> $require the project's other requirements
     * @param array<string, mixed>|null $repository the repository the tool comes from; null = this checkout, copied
     */
    private function createProject(string $dir, array $require, ?array $repository = null): void
    {
        mkdir($dir . '/src', 0777, true);
        mkdir($dir . '/tests');
        $composer = [
            'name' => 'example/installed-strain',
            'type' => 'project',
            'repositories' => [$repository ?? ['type' => 'path', 'url' => self::root(), 'options' => ['symlink' => false]]],
            'require-dev' => ['mesour/php-strain' => '@dev', ...$require],
            'autoload' => ['psr-4' => ['Example\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['Example\\Tests\\' => 'tests/']],
            // The root project decides about plugins; the tool needs none of its dependencies' plugins.
            'config' => ['allow-plugins' => ['infection/extension-installer' => false]],
        ];
        file_put_contents($dir . '/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        file_put_contents($dir . '/src/Price.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Example;

            final class Price
            {
                public function total(int $unit, int $count): int
                {
                    return $unit * $count + 1;
                }
            }
            PHP);
        file_put_contents($dir . '/tests/PriceTest.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Example\Tests;

            use Example\Price;
            use PHPUnit\Framework\TestCase;

            final class PriceTest extends TestCase
            {
                public function testTotal(): void
                {
                    self::assertSame(7, (new Price())->total(2, 3));
                }
            }
            PHP);
        file_put_contents($dir . '/phpunit.xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                     xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
                     bootstrap="vendor/autoload.php"
                     failOnWarning="true">
                <testsuites>
                    <testsuite name="default">
                        <directory>tests</directory>
                    </testsuite>
                </testsuites>
                <source>
                    <include>
                        <directory>src</directory>
                    </include>
                </source>
            </phpunit>
            XML);
        file_put_contents($dir . '/infection.json5', json_encode([
            'source' => ['directories' => ['src']],
            'tmpDir' => $this->tmp . '/work',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Runs Composer non-interactively in $dir; skips the test when its output says there is no network.
     *
     * @param list<string> $args
     * @return array{int, string} exit code and combined output
     */
    private function composer(string $dir, array $args, bool $expectSuccess = true): array
    {
        $env = [
            'COMPOSER_CACHE_DIR' => self::root() . '/.phpunit.cache/composer',
            'COMPOSER_NO_INTERACTION' => '1',
            // The checkout is mounted with another owner in the container; Composer reads its version from git.
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'safe.directory',
            'GIT_CONFIG_VALUE_0' => '*',
        ];
        [$code, $out, $err] = self::exec(['composer', ...$args, '--no-interaction', '--no-progress', '--no-ansi'], $dir, $env);
        $output = $out . $err;
        if ($code !== 0 && preg_match(self::OFFLINE, $output) === 1) {
            self::markTestSkipped("Composer cannot reach the network:\n" . $output);
        }
        if ($expectSuccess) {
            self::assertSame(0, $code, 'composer ' . implode(' ', $args) . " exited $code:\n$output");
        }

        return [$code, $output];
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env added to this process's environment
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private static function exec(array $command, string $cwd, array $env = []): array
    {
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env + getenv());
        self::assertIsResource($process);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = $err = '';
        while (!feof($pipes[1]) || !feof($pipes[2])) {
            $read = array_filter([$pipes[1], $pipes[2]], static fn ($pipe): bool => !feof($pipe));
            $write = $except = null;
            if (stream_select($read, $write, $except, 1) === false) {
                break;
            }
            foreach ($read as $pipe) {
                $chunk = (string) fread($pipe, 65536);
                $pipe === $pipes[1] ? $out .= $chunk : $err .= $chunk;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    private static function copy(string $from, string $to): void
    {
        if (!is_dir($from)) {
            is_dir(dirname($to)) || mkdir(dirname($to), 0777, true);
            copy($from, $to);
            chmod($to, fileperms($from) & 0777);

            return;
        }
        foreach (array_diff(scandir($from), ['.', '..']) as $entry) {
            self::copy($from . '/' . $entry, $to . '/' . $entry);
        }
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }
}
