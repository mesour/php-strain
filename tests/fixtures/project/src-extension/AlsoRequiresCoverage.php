<?php

declare(strict_types=1);

namespace Fixture\Extension;

use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * A second PHPUnit extension that requires code coverage collection, see phpunit.extension-coverage.xml; but not in a
 * fallback run (where the environment variable STRAIN_FALLBACK_JOB is set): PHPUnit's own process would collect the
 * coverage there, which needs a coverage driver (PCOV, Xdebug) this suite's environment may lack, and a project that
 * uses such an extension has.
 */
final class AlsoRequiresCoverage implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        if (getenv('STRAIN_FALLBACK_JOB') === false) {
            $facade->requireCodeCoverageCollection();
        }
    }
}
