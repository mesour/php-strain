<?php

declare(strict_types=1);

namespace Fixture\TestsIssueFilter;

use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;

/** Tests whose issue PHPUnit's own issue filter drops, so PHPUnit reports both as passing. */
final class IssueFilterTest extends TestCase
{
    #[IgnoreDeprecations]
    public function testIgnoredDeprecation(): void
    {
        trigger_error('ignored deprecation', E_USER_DEPRECATED);

        self::assertTrue(true);
    }

    /** This file is outside <source>, and warnings are restricted to it. */
    public function testOutsideSourceWarning(): void
    {
        trigger_error('warning outside the source', E_USER_WARNING);

        self::assertTrue(true);
    }
}
