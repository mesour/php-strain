<?php

declare(strict_types=1);

namespace Fixture\TestsMutate;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class ProcessTest extends TestCase
{
    private static bool $alarmLeft = false;

    public function testSpinCountsDown(): void
    {
        // Leaves an alarm pending after the first run in a process (the runner's warm-up), as a test with a
        // time limit of its own can, so the runner's parent has to cancel it.
        if (getenv('FIXTURE_LEAVE_ALARM') === '1' && !self::$alarmLeft) {
            self::$alarmLeft = true;
            pcntl_alarm(1);
        }
        // Lets a test show that the runner's hard deadline holds when the alarm cannot fire.
        if (getenv('FIXTURE_IGNORE_ALARM') === '1') {
            pcntl_signal(SIGALRM, SIG_IGN);
        }
        // Run during the warm-up, this leaves the runner's parent with children the kernel reaps on its own.
        if (getenv('FIXTURE_IGNORE_SIGCHLD') === '1') {
            pcntl_signal(SIGCHLD, SIG_IGN);
        }
        // Leaves a file named after the process when PHP shuts the process down normally.
        if (getenv('FIXTURE_SHUTDOWN_MARKERS') !== false) {
            $dir = getenv('FIXTURE_SHUTDOWN_MARKERS');
            register_shutdown_function(static function () use ($dir): void {
                touch($dir . '/' . getmypid());
            });
        }

        self::assertSame(3, (new Calc())->spin(3));
    }

    public function testQuitKeepsRunning(): void
    {
        // Lets a test show how a child that vanishes without a verdict and without a deadline is classified.
        if (getenv('FIXTURE_KILL_CHILDREN') === '1' && \Strain\Runtime\M::$id !== 0) {
            posix_kill(posix_getpid(), SIGKILL);
        }
        echo 'printed before quit';
        // Deliberately left open: nothing of it may reach the runner's output, even if the process ends here.
        ob_start();
        echo 'buffered before quit';

        self::assertSame('running', (new Calc())->quit(false));
    }

    // Weak on purpose: null is accepted, so a broken index is given away only by its warning.
    public function testHeadOfSingleItem(): void
    {
        $head = (new Calc())->head([7]);

        self::assertTrue($head === 7 || $head === null);
    }
}
