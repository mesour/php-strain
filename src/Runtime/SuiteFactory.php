<?php

declare(strict_types=1);

namespace Strain\Runtime;

use PHPUnit\Framework\TestSuite;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * The part of PhpUnitAdapter whose PHPUnit API differs between majors: applying the configuration's PHP settings,
 * bootstrapping the extensions, building the test suite and starting the run. Each implementation names only classes
 * of the majors it is for, and the adapter loads only the one for the running major (see autoload.php).
 */
interface SuiteFactory
{
    /** Applies <php> of the configuration (ini settings, constants, globals, environment) as PHPUnit's Application does. */
    public function applyPhpSettings(Configuration $configuration): void;

    /**
     * Loads the PHAR extensions of the configuration's extensionsDirectory and bootstraps its <extensions>, as PHPUnit's
     * Application does (an extension that cannot be loaded or bootstrapped is a test runner warning, as there). Must run
     * before the event facade is sealed: the extensions register their subscribers.
     *
     * @return list<string> the class names of the extensions that required code coverage collection
     */
    public function bootstrapExtensions(Configuration $configuration): array;

    /**
     * The seed of the run's random order (and on PHPUnit 13 of the random number generators it seeds), null when the
     * run uses none: the configuration's, which PHPUnit takes from the clock unless the command line gives one.
     */
    public function randomSeed(Configuration $configuration): ?int;

    /** Builds fresh test objects from the configuration, as PHPUnit's Application builds the test suite. */
    public function load(Configuration $configuration): TestSuite;

    /**
     * Orders and filters a loaded suite as PHPUnit's TextUI\TestRunner::run() does before it runs it. With $startRun
     * also the events run() emits on the way: TestRunner\Started first, TestSuite\Sorted where it sorts, and
     * TestRunner\ExecutionStarted last (the filter emits TestSuite\Filtered either way).
     */
    public function order(Configuration $configuration, TestSuite $suite, bool $startRun): void;
}
