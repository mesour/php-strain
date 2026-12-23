<?php

declare(strict_types=1);

// Declares the deprecation trigger before PHPUnit configures it: PHPUnit 13 does that before it loads the test files
// (11 and 12 after), so a trigger declared only by a test file is not declared for 13.
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tests-deprecation-trigger/support/deprecate.php';
