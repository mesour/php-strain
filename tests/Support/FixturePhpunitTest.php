<?php

declare(strict_types=1);

namespace Strain\Tests\Support;

use PHPUnit\Framework\TestCase;

final class FixturePhpunitTest extends TestCase
{
    /** Unset STRAIN_FIXTURE_PHPUNIT means the tool's own vendor, which requires PHPUnit 11. */
    public function testMajorIsTheChosenFixtureVendorsMajor(): void
    {
        $chosen = getenv('STRAIN_FIXTURE_PHPUNIT');

        self::assertSame($chosen === false || $chosen === '' ? 11 : (int) $chosen, FixturePhpunit::major());
    }

    public function testRequireMajorPassesOnTheFixturesMajor(): void
    {
        FixturePhpunit::requireMajor($this, 9, FixturePhpunit::major());

        $this->addToAssertionCount(1);
    }

    public function testRequireMajorSkipsNamingTheMajors(): void
    {
        $other = FixturePhpunit::major() === 10 ? 12 : 10;

        try {
            FixturePhpunit::requireMajor($this, $other, 14);
        } catch (\PHPUnit\Framework\SkippedWithMessageException $e) {
            self::assertSame(sprintf('needs PHPUnit %d, 14, fixture has %d', $other, FixturePhpunit::major()), $e->getMessage());

            return;
        }

        self::fail('requireMajor() did not skip');
    }
}
