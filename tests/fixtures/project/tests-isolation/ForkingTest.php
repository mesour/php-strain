<?php

declare(strict_types=1);

namespace Fixture\TestsIsolation;

use Fixture\Isolation;
use PHPUnit\Framework\TestCase;

// Forks a child that reaches add() and ends with exit(), which runs the shutdown functions it inherited; the child's
// PID goes to the file STRAIN_FIXTURE_FORK_LOG names.
final class ForkingTest extends TestCase
{
    public function testForks(): void
    {
        $pid = pcntl_fork();
        if ($pid === 0) {
            (new Isolation())->add(1, 1);
            exit(0);
        }
        file_put_contents((string) getenv('STRAIN_FIXTURE_FORK_LOG'), (string) $pid);
        pcntl_waitpid($pid, $status);
        self::assertSame(3, (new Isolation())->max(3, 2));
    }
}
