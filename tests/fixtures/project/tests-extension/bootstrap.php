<?php

declare(strict_types=1);

// The bootstrap of phpunit.extension-*.xml: the fixture project's, and the extensions of src-extension/.
require dirname(__DIR__) . '/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Fixture\\Extension\\')) {
        $file = dirname(__DIR__) . '/src-extension/' . substr($class, strlen('Fixture\\Extension\\')) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
