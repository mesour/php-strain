<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Fixture\\') && !str_starts_with($class, 'Fixture\\Tests\\')) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen('Fixture\\'))) . '.php';

        if (is_file($file)) {
            require $file;
        }
    }
});
