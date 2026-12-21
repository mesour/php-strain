<?php

declare(strict_types=1);

namespace Fixture\TestsIssues;

use PHPUnit\Framework\TestCase;

/** Tests that pass but report an issue; whether the issue fails the run depends on the failOn* settings. */
final class IssuesTest extends TestCase
{
    public function testSuppressedWarning(): void
    {
        $values = [];

        self::assertNull(@$values['missing']);
    }

    public function testPhpWarning(): void
    {
        $values = [];

        self::assertNull($values['missing']);
    }

    public function testUserWarning(): void
    {
        trigger_error('user warning', E_USER_WARNING);

        self::assertTrue(true);
    }

    public function testRisky(): void
    {
    }

    public function testDeprecation(): void
    {
        trigger_error('user deprecation', E_USER_DEPRECATED);

        self::assertTrue(true);
    }

    public function testNotice(): void
    {
        trigger_error('user notice', E_USER_NOTICE);

        self::assertTrue(true);
    }

    public function testSkipped(): void
    {
        self::markTestSkipped('not today');
    }
}
