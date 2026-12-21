<?php

declare(strict_types=1);

namespace Strain\Runtime;

/** Result of one test as the mutation run sees it. */
enum Outcome: string
{
    case Pass = 'pass';
    /** The test failed or errored. */
    case Fail = 'fail';
    /**
     * The test reported an issue that makes PHPUnit's run fail as Infection runs it: a warning or a
     * risky test unless phpunit.xml sets failOnWarning or failOnRisky to false, a deprecation, notice,
     * skipped or incomplete test when phpunit.xml fails on it.
     */
    case Warned = 'warned';
    /** The test was skipped, marked incomplete or never reached. */
    case Skipped = 'skipped';
}
