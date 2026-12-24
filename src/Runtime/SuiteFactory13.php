<?php

declare(strict_types=1);

namespace Strain\Runtime;

use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\TestSuite\TestSuiteBuilder as EventTestSuiteBuilder;
use PHPUnit\Framework\TestSuite;
use PHPUnit\Runner\ErrorHandler;
use PHPUnit\Runner\ExecutionOrder\ReorderPipeline;
use PHPUnit\Runner\Extension\ExtensionBootstrapper;
use PHPUnit\Runner\Extension\ExtensionFacade;
use PHPUnit\Runner\Extension\PharLoader;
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

    public function bootstrapExtensions(Configuration $configuration): array
    {
        $emitter = EventFacade::emitter();
        if ($configuration->hasPharExtensionDirectory()) {
            (new PharLoader($emitter))->loadPharExtensionsInDirectory($configuration->pharExtensionDirectory());
        }

        // A facade per extension, so that each one requiring code coverage collection is named; the facade only
        // keeps these requests, the subscribers go to the event facade.
        $requiringCoverage = [];
        foreach ($configuration->extensionBootstrappers() as $extension) {
            $facade = new ExtensionFacade();
            (new ExtensionBootstrapper($configuration, $facade, $emitter))->bootstrap($extension['className'], $extension['parameters']);
            if ($facade->requiresCodeCoverageCollection()) {
                $requiringCoverage[] = $extension['className'];
            }
        }

        return $requiringCoverage;
    }

    /** The seed is the configuration's: a given one comes to the configuration as --random-seed, see PhpUnitAdapter::boot(). */
    public function randomSeed(Configuration $configuration): ?int
    {
        return $configuration->seedRandomNumberGenerators() ? $configuration->randomSeed() : null;
    }

    public function load(Configuration $configuration): TestSuite
    {
        // As the Application: an issue raised while the suite is built outside of a test case's context (loading a
        // test file) is an issue of the test run, one raised in a data provider is replayed for its test.
        $errorHandler = ErrorHandler::instance();
        $errorHandler->registerForNonTestCaseContext();
        try {
            // No test index (cacheTestIndex): it only spares loading files that hold no selected test.
            return (new TestSuiteBuilder(EventFacade::emitter()))->build($configuration);
        } finally {
            $errorHandler->restoreForNonTestCaseContext();
        }
    }

    public function order(Configuration $configuration, TestSuite $suite, bool $startRun): void
    {
        $emitter = EventFacade::emitter();
        if ($startRun) {
            $emitter->testRunnerStarted();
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
            if ($startRun) {
                $emitter->testSuiteSorted(
                    $configuration->executionOrder(),
                    $configuration->executionOrderDefects(),
                    $configuration->resolveDependencies(),
                    $pipeline->describe(),
                );
            }
        }

        (new TestSuiteFilterProcessor($emitter))->process($configuration, $suite);

        if ($startRun) {
            $emitter->testRunnerExecutionStarted(EventTestSuiteBuilder::from($suite));
        }
    }
}
