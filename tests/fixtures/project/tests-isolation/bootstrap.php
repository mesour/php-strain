<?php

declare(strict_types=1);

// The bootstrap of phpunit.isolation-*.xml: the fixture project's, the source of src-isolation/, then a call into that
// source, so that a mutant of Fixture\Isolation::boot() can make the bootstrap throw. PHPUnit runs it in its own
// process and in every child it starts for an isolated test.
require dirname(__DIR__) . '/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    if ($class === 'Fixture\\Isolation') {
        require dirname(__DIR__) . '/src-isolation/Isolation.php';
    }
});

(new \Fixture\Isolation())->boot(1);
