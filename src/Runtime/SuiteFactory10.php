<?php

declare(strict_types=1);

namespace Strain\Runtime;

use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\TestSuite\TestSuiteBuilder as EventTestSuiteBuilder;
use PHPUnit\Framework\TestSuite;
use PHPUnit\Runner\ErrorHandler;
use PHPUnit\Runner\Extension\ExtensionBootstrapper;
use PHPUnit\Runner\Extension\Facade as ExtensionFacade;
use PHPUnit\Runner\Extension\PharLoader;
use PHPUnit\Runner\ResultCache\NullResultCache;
use PHPUnit\Runner\TestSuiteSorter;
use PHPUnit\TextUI\Configuration\Configuration;
use PHPUnit\TextUI\Configuration\PhpHandler;
use PHPUnit\TextUI\Configuration\TestSuiteBuilder;
use PHPUnit\TextUI\TestSuiteFilterProcessor;

/** SuiteFactory for PHPUnit 10.5, 11.5 and 12, as their Application and TextUI\TestRunner do it. */
final class SuiteFactory10 implements SuiteFactory
{
    /**
     * @param int|null $randomSeed the seed of a random order instead of the configuration's (a run of PHPUnit takes
     *                             the clock's second); PHPUnit 12 warns when --random-order-seed comes without
     *                             --order-by=random, so the seed is not put on the command line
     */
    public function __construct(private readonly ?int $randomSeed = null)
    {
    }

    public function randomSeed(Configuration $configuration): ?int
    {
        return $configuration->executionOrder() === TestSuiteSorter::ORDER_RANDOMIZED
            ? $this->randomSeed ?? $configuration->randomOrderSeed()
            : null;
    }

    public function applyPhpSettings(Configuration $configuration): void
    {
        (new PhpHandler())->handle($configuration->php());
    }

    public function bootstrapExtensions(Configuration $configuration): array
    {
        if ($configuration->hasPharExtensionDirectory()) {
            (new PharLoader())->loadPharExtensionsInDirectory($configuration->pharExtensionDirectory());
        }

        // A facade per extension, so that each one requiring code coverage collection is named; the facade only
        // keeps these requests, the subscribers go to the event facade.
        $requiringCoverage = [];
        $exportObjects = false;
        foreach ($configuration->extensionBootstrappers() as $extension) {
            $facade = new ExtensionFacade();
            (new ExtensionBootstrapper($configuration, $facade))->bootstrap($extension['className'], $extension['parameters']);
            if ($facade->requiresCodeCoverageCollection()) {
                $requiringCoverage[] = $extension['className'];
            }
            // PHPUnit 10.5 only: an extension can ask for the objects in the events' test data to be exported.
            $exportObjects = $exportObjects || (method_exists($facade, 'requiresExportOfObjects') && $facade->requiresExportOfObjects());
        }
        if ($exportObjects) {
            EventFacade::emitter()->exportObjects();
        }

        return $requiringCoverage;
    }

    public function load(Configuration $configuration): TestSuite
    {
        // As PHPUnit 12's Application does: deprecations raised while the suite is built (loading test files,
        // data providers) are kept and then count for the tests they belong to, see ErrorHandler::enable().
        $errorHandler = ErrorHandler::instance();
        $collectDeprecations = method_exists($errorHandler, 'registerDeprecationHandler');
        if ($collectDeprecations) {
            $errorHandler->registerDeprecationHandler();
        }
        try {
            return (new TestSuiteBuilder())->build($configuration);
        } finally {
            if ($collectDeprecations) {
                $errorHandler->restoreDeprecationHandler();
            }
        }
    }

    public function order(Configuration $configuration, TestSuite $suite, bool $startRun): void
    {
        $emitter = EventFacade::emitter();
        if ($startRun) {
            $emitter->testRunnerStarted();
        }

        if ($configuration->executionOrder() === TestSuiteSorter::ORDER_RANDOMIZED) {
            mt_srand((int) $this->randomSeed($configuration));
        }

        // Without a result cache, ordering defects first changes nothing, so only the order and the dependencies sort.
        if ($configuration->executionOrder() !== TestSuiteSorter::ORDER_DEFAULT
            || $configuration->resolveDependencies()) {
            (new TestSuiteSorter(new NullResultCache()))->reorderTestsInSuite(
                $suite,
                $configuration->executionOrder(),
                $configuration->resolveDependencies(),
                TestSuiteSorter::ORDER_DEFAULT,
            );
        }
        // TestRunner::run() emits it whenever it sorts, which a defects-first order alone also makes it do.
        if ($startRun && ($configuration->executionOrder() !== TestSuiteSorter::ORDER_DEFAULT
            || $configuration->executionOrderDefects() !== TestSuiteSorter::ORDER_DEFAULT
            || $configuration->resolveDependencies())) {
            $emitter->testSuiteSorted(
                $configuration->executionOrder(),
                $configuration->executionOrderDefects(),
                $configuration->resolveDependencies(),
            );
        }

        (new TestSuiteFilterProcessor())->process($configuration, $suite);

        if ($startRun) {
            $emitter->testRunnerExecutionStarted(EventTestSuiteBuilder::from($suite));
        }
    }
}
