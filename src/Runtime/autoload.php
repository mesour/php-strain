<?php

declare(strict_types=1);

// Loads the runtime inside the target project's process without Composer.
// Skips files whose class is already declared (e.g. by Composer's PSR-4 loader).

foreach (['M', 'SourceInterceptor', 'Outcome', 'PhpUnitAdapter', 'BaselineFailed', 'UnsupportedSuite', 'RecordRun', 'MutationPlan', 'WarmUpPlan', 'ForkRunner', 'FallbackJob', 'FallbackCommand', 'FallbackResult', 'FallbackTests', 'FallbackRecord', 'FallbackRunner', 'Reassignment', 'ColdRun'] as $class) {
    if (!class_exists('Strain\\Runtime\\' . $class, false)) {
        require_once __DIR__ . '/' . $class . '.php';
    }
}

// The suite factories are not loaded here: PhpUnitAdapter::boot() loads the one it picks, by path.
