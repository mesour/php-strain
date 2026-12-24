<?php

declare(strict_types=1);

// The bootstrap of phpunit.fallback-outside.xml: tests-fallback/bootstrap.php, then a call into the source, which every
// PHPUnit process runs before any test.
require dirname(__DIR__) . '/bootstrap.php';

(new \Fixture\Fallback\Subject())->boot(1);
