<?php

declare(strict_types=1);

namespace Strain\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * The PHPUnit the fixture project runs: the vendor tests/fixtures/project/vendor points at, chosen
 * by STRAIN_FIXTURE_PHPUNIT (see tests/bootstrap.php). The tool's own suite always runs on its own
 * PHPUnit; only the subprocesses that load the fixture project's autoloader run this one.
 */
final class FixturePhpunit
{
    /** The majors that have a fixture vendor in tests/fixtures/phpunit-<major>. */
    public const MAJORS = [10, 11, 12, 13];

    private static ?int $major = null;

    /** The major of phpunit/phpunit installed in the fixture project's vendor. */
    public static function major(): int
    {
        if (self::$major === null) {
            $installed = require dirname(__DIR__) . '/fixtures/project/vendor/composer/installed.php';
            $version = $installed['versions']['phpunit/phpunit']['pretty_version'] ?? null;
            if (!is_string($version) || preg_match('/^(\d+)\./', $version, $m) !== 1) {
                throw new \LogicException('the fixture project has no phpunit/phpunit installed');
            }
            self::$major = (int) $m[1];
        }

        return self::$major;
    }

    /** Skips $test unless the fixture runs one of $majors. */
    public static function requireMajor(TestCase $test, int ...$majors): void
    {
        $major = self::major();
        if (!in_array($major, $majors, true)) {
            $test::markTestSkipped(sprintf('needs PHPUnit %s, fixture has %d', implode(', ', $majors), $major));
        }
    }
}
