<?php

declare(strict_types=1);

namespace Strain\Runtime;

use PHPUnit\Framework\TestSuite;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * The part of PhpUnitAdapter whose PHPUnit API differs between majors: applying the configuration's PHP settings
 * and building the test suite. Each implementation names only classes of the majors it is for, and the adapter
 * loads only the one for the running major (see autoload.php).
 */
interface SuiteFactory
{
    /** Applies <php> of the configuration (ini settings, constants, globals, environment) as PHPUnit's Application does. */
    public function applyPhpSettings(Configuration $configuration): void;

    /** Builds fresh test objects from the configuration, ordered and filtered as PHPUnit's test runner would. */
    public function build(Configuration $configuration): TestSuite;
}
