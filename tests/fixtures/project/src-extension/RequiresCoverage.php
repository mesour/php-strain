<?php

declare(strict_types=1);

namespace Fixture\Extension;

use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/** A PHPUnit extension that requires code coverage collection, see phpunit.extension-coverage.xml. */
final class RequiresCoverage implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->requireCodeCoverageCollection();
    }
}
