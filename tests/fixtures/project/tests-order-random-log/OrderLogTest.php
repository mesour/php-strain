<?php

declare(strict_types=1);

namespace Fixture\TestsOrderRandomLog;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

/**
 * Eight tests in random order; each covers Calc::add() without deciding by it (its mutants escape, so every run of
 * the class runs all of them) and appends "<pid> <test> <mt_rand()>" to the file STRAIN_ORDER_LOG names.
 */
final class OrderLogTest extends TestCase
{
    private static function log(string $test): void
    {
        self::assertIsInt((new Calc())->add(1, 2));
        $file = getenv('STRAIN_ORDER_LOG');
        if (is_string($file) && $file !== '') {
            file_put_contents($file, sprintf("%d %s %d\n", getmypid(), $test, mt_rand()), FILE_APPEND | LOCK_EX);
        }
    }

    public function testFirst(): void
    {
        self::log(__FUNCTION__);
    }

    public function testSecond(): void
    {
        self::log(__FUNCTION__);
    }

    public function testThird(): void
    {
        self::log(__FUNCTION__);
    }

    public function testFourth(): void
    {
        self::log(__FUNCTION__);
    }

    public function testFifth(): void
    {
        self::log(__FUNCTION__);
    }

    public function testSixth(): void
    {
        self::log(__FUNCTION__);
    }

    public function testSeventh(): void
    {
        self::log(__FUNCTION__);
    }

    public function testEighth(): void
    {
        self::log(__FUNCTION__);
    }
}
