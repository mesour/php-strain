<?php

declare(strict_types=1);

// Loads the runtime inside the target project's process without Composer.
// Skips files whose class is already declared (e.g. by Composer's PSR-4 loader).

foreach (['M', 'SourceInterceptor', 'Outcome', 'PhpUnitAdapter', 'BaselineFailed', 'UnsupportedSuite', 'RecordRun', 'MutationPlan', 'WarmUpPlan', 'ForkRunner'] as $class) {
    if (!class_exists('Strain\\Runtime\\' . $class, false)) {
        require_once __DIR__ . '/' . $class . '.php';
    }
}

// The suite factories are loaded only when the adapter picks one: each names PHPUnit classes that exist only on the
// majors it is for.
spl_autoload_register(static function (string $class): void {
    if (in_array($class, ['Strain\\Runtime\\SuiteFactory', 'Strain\\Runtime\\SuiteFactory10', 'Strain\\Runtime\\SuiteFactory13'], true)) {
        require_once __DIR__ . '/' . substr($class, strlen('Strain\\Runtime\\')) . '.php';
    }
});
