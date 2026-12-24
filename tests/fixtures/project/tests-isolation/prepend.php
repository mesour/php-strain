<?php

declare(strict_types=1);

// A project's own auto_prepend_file: creates <dir>/project-prepend.<pid> in the directory the environment variable
// STRAIN_FIXTURE_PREPEND_DIR names, if set.
(static function (): void {
    $dir = getenv('STRAIN_FIXTURE_PREPEND_DIR');
    if (is_string($dir) && $dir !== '') {
        touch($dir . '/project-prepend.' . getmypid());
    }
})();
