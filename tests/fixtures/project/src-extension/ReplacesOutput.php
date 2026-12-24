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
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * A PHPUnit extension that replaces PHPUnit's output with its own, printed while it bootstraps and on the run's events,
 * see phpunit.extension-output.xml. When the environment variable its parameter "log" names holds a path, its bootstrap
 * appends "replaces-output <pid>" there, so a test can tell that it ran.
 */
final class ReplacesOutput implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->replaceOutput();
        $facade->replaceProgressOutput();
        $facade->replaceResultOutput();
        print "Output of the extension while it bootstraps\n";

        $file = $parameters->has('log') ? getenv($parameters->get('log')) : false;
        if (is_string($file) && $file !== '') {
            file_put_contents($file, 'replaces-output ' . getmypid() . "\n", FILE_APPEND | LOCK_EX);
        }

        $print = static function (object $event): void {
            print 'Output of the extension on ' . $event::class . "\n";
        };
        $facade->registerSubscribers(
            new class ($print) implements StartedSubscriber {
                public function __construct(private readonly \Closure $print) {}
                public function notify(Started $event): void { ($this->print)($event); }
            },
            new class ($print) implements ExecutionStartedSubscriber {
                public function __construct(private readonly \Closure $print) {}
                public function notify(ExecutionStarted $event): void { ($this->print)($event); }
            },
            new class ($print) implements PreparationStartedSubscriber {
                public function __construct(private readonly \Closure $print) {}
                public function notify(PreparationStarted $event): void { ($this->print)($event); }
            },
            new class ($print) implements ExecutionFinishedSubscriber {
                public function __construct(private readonly \Closure $print) {}
                public function notify(ExecutionFinished $event): void { ($this->print)($event); }
            },
            new class ($print) implements FinishedSubscriber {
                public function __construct(private readonly \Closure $print) {}
                public function notify(Finished $event): void { ($this->print)($event); }
            },
        );
    }
}
