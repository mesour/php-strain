<?php

declare(strict_types=1);

namespace Fixture\Extension;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;
use PHPUnit\Event\TestRunner\Finished;
use PHPUnit\Event\TestRunner\FinishedSubscriber;
use PHPUnit\Event\TestRunner\Started;
use PHPUnit\Event\TestRunner\StartedSubscriber;
use PHPUnit\Event\TestSuite\Sorted as TestSuiteSorted;
use PHPUnit\Event\TestSuite\SortedSubscriber as TestSuiteSortedSubscriber;
use PHPUnit\Event\TestSuite\Started as TestSuiteStarted;
use PHPUnit\Event\TestSuite\StartedSubscriber as TestSuiteStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * A PHPUnit extension the tests of phpunit.extension-*.xml need: it opens the gate (self::$started) on
 * TestRunner\Started, which GateTest checks. When the environment variable its parameter "log" names holds a path, it
 * appends a line per event it subscribes to there ("<event> <pid>", the event's class below PHPUnit\Event), after a
 * first line that shows the parameters it got.
 */
final class StartedGate implements Extension
{
    public static bool $started = false;

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $file = $parameters->has('log') ? getenv($parameters->get('log')) : false;
        $log = static function (string $line) use ($file): void {
            if (is_string($file) && $file !== '') {
                file_put_contents($file, $line . ' ' . getmypid() . "\n", FILE_APPEND | LOCK_EX);
            }
        };
        $log('bootstrap mark=' . ($parameters->has('mark') ? $parameters->get('mark') : '(none)'));
        $logEvent = static function (object $event) use ($log): void {
            $log(substr($event::class, strlen('PHPUnit\\Event\\')));
        };

        $facade->registerSubscribers(
            new class ($logEvent) implements StartedSubscriber {
                public function __construct(private readonly \Closure $log) {}
                public function notify(Started $event): void { StartedGate::$started = true; ($this->log)($event); }
            },
            new class ($logEvent) implements TestSuiteSortedSubscriber {
                public function __construct(private readonly \Closure $log) {}
                public function notify(TestSuiteSorted $event): void { ($this->log)($event); }
            },
            new class ($logEvent) implements ExecutionStartedSubscriber {
                public function __construct(private readonly \Closure $log) {}
                public function notify(ExecutionStarted $event): void { ($this->log)($event); }
            },
            new class ($logEvent) implements TestSuiteStartedSubscriber {
                public function __construct(private readonly \Closure $log) {}
                public function notify(TestSuiteStarted $event): void { ($this->log)($event); }
            },
            new class ($logEvent) implements PreparationStartedSubscriber {
                public function __construct(private readonly \Closure $log) {}
                public function notify(PreparationStarted $event): void { ($this->log)($event); }
            },
            new class ($logEvent) implements ExecutionFinishedSubscriber {
                public function __construct(private readonly \Closure $log) {}
                public function notify(ExecutionFinished $event): void { ($this->log)($event); }
            },
            new class ($logEvent) implements FinishedSubscriber {
                public function __construct(private readonly \Closure $log) {}
                public function notify(Finished $event): void { ($this->log)($event); }
            },
        );
    }
}
