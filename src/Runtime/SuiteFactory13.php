<?php

declare(strict_types=1);

namespace Strain\Runtime;

use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Framework\TestSuite;
use PHPUnit\Runner\ErrorHandler;
use PHPUnit\Runner\ExecutionOrder\ReorderPipeline;
use PHPUnit\Runner\RandomNumberGeneratorSeeder;
use PHPUnit\Runner\TestRunHistory\NullTestRunHistory;
use PHPUnit\Runner\TestSuiteSorter;
use PHPUnit\TextUI\Configuration\Configuration;
use PHPUnit\TextUI\Configuration\PhpHandler;
use PHPUnit\TextUI\Configuration\TestSuiteBuilder;
use PHPUnit\TextUI\TestSuiteFilterProcessor;
use PHPUnit\Util\DifferBuilder;

/** SuiteFactory for PHPUnit 13, as its Application and TextUI\TestRunner do it. */
final class SuiteFactory13 implements SuiteFactory
{
    public function applyPhpSettings(Configuration $configuration): void
    {
        (new PhpHandler(EventFacade::emitter()))->handle($configuration->php());
        // As the Application does before it runs anything: the context lines of a failed comparison's diff (diffContext).
        DifferBuilder::configureComparatorFactory();
    }

    /** The seed is the configuration's: a given one comes to the configuration as --random-seed, see PhpUnitAdapter::boot(). */
    public function randomSeed(Configuration $configuration): ?int
    {
        return $configuration->seedRandomNumberGenerators() ? $configuration->randomSeed() : null;
    }

    public function build(Configuration $configuration): TestSuite
    {
        $emitter = EventFacade::emitter();

        // As the Application: an issue raised while the suite is built outside of a test case's context (loading a
        // test file) is an issue of the test run, one raised in a data provider is replayed for its test.
        $errorHandler = ErrorHandler::instance();
        $errorHandler->registerForNonTestCaseContext();
        try {
            // No test index (cacheTestIndex): it only spares loading files that hold no selected test.
            $suite = (new TestSuiteBuilder($emitter))->build($configuration);
        } finally {
            $errorHandler->restoreForNonTestCaseContext();
        }

        // As TextUI\TestRunner::run(), without a test run history: the adapter records none, so orders that need
        // one (defects, duration) order as PHPUnit does on a project's first run.
        (new RandomNumberGeneratorSeeder($configuration))->seed();
        $pipeline = ReorderPipeline::fromConfiguration(
            $configuration->executionOrder(),
            $configuration->executionOrderDefects(),
            $configuration->resolveDependencies(),
            $configuration->randomSeed(),
        );
        if (!$pipeline->isEmpty()) {
            (new TestSuiteSorter(new NullTestRunHistory()))->apply($suite, $pipeline);
        }

        (new TestSuiteFilterProcessor($emitter))->process($configuration, $suite);

        return $suite;
    }
}
