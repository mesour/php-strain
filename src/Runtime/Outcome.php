<?php

declare(strict_types=1);

namespace Strain\Runtime;

/** Result of one test as the mutation run sees it. */
enum Outcome: string
{
    case Pass = 'pass';
    /** The test failed or errored. */
    case Fail = 'fail';
    /** The test passed but triggered a PHP warning (`E_WARNING`). */
    case Warned = 'warned';
    /** The test was skipped, marked incomplete or never reached. */
    case Skipped = 'skipped';
}
