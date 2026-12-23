<?php

declare(strict_types=1);

namespace Strain\Runtime;

use PHPUnit\Framework\TestSuite;
use PHPUnit\Runner\ErrorHandler;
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

    public function build(Configuration $configuration): TestSuite
    {
        // As PHPUnit 12's Application does: deprecations raised while the suite is built (loading test files,
        // data providers) are kept and then count for the tests they belong to, see ErrorHandler::enable().
        $errorHandler = ErrorHandler::instance();
        $collectDeprecations = method_exists($errorHandler, 'registerDeprecationHandler');
        if ($collectDeprecations) {
            $errorHandler->registerDeprecationHandler();
        }
        try {
            $suite = (new TestSuiteBuilder())->build($configuration);
        } finally {
            if ($collectDeprecations) {
                $errorHandler->restoreDeprecationHandler();
            }
        }

        if ($configuration->executionOrder() === TestSuiteSorter::ORDER_RANDOMIZED) {
            mt_srand((int) $this->randomSeed($configuration));
        }

        if ($configuration->executionOrder() !== TestSuiteSorter::ORDER_DEFAULT
            || $configuration->resolveDependencies()) {
            (new TestSuiteSorter(new NullResultCache()))->reorderTestsInSuite(
                $suite,
                $configuration->executionOrder(),
                $configuration->resolveDependencies(),
                TestSuiteSorter::ORDER_DEFAULT,
            );
        }

        (new TestSuiteFilterProcessor())->process($configuration, $suite);

        return $suite;
    }
}
