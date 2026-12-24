<?php

declare(strict_types=1);

// The bootstrap of phpunit.fallback-probe*.xml: tests-fallback/bootstrap.php, then a call into the source that runs the
// line of either() but not its comparison, in every PHPUnit process before any test.
require dirname(__DIR__) . '/bootstrap.php';

(new \Fixture\Fallback\ProbeSubject())->either(true, 0);
