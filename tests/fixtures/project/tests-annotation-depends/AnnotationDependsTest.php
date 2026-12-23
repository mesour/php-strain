<?php

declare(strict_types=1);

namespace Fixture\TestsAnnotationDepends;

use PHPUnit\Framework\TestCase;

/** A dependency declared only in a doc-comment: PHPUnit 10 and 11 read it, PHPUnit 12 and newer ignore it. */
final class AnnotationDependsTest extends TestCase
{
    public function testProducer(): void
    {
        self::assertTrue(true);
    }

    /**
     * @depends testProducer
     */
    public function testConsumer(): void
    {
        self::assertTrue(true);
    }
}
