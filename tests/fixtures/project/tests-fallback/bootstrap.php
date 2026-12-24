<?php

declare(strict_types=1);

// The bootstrap of phpunit.fallback-*.xml: the fixture project's, and the source of src-fallback/. It calls no source.
require dirname(__DIR__) . '/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Fixture\\Fallback\\')) {
        $file = dirname(__DIR__) . '/src-fallback/' . substr($class, strlen('Fixture\\Fallback\\')) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
