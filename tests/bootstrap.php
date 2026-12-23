<?php

declare(strict_types=1);

/*
 * Loads the tool's autoloader and points the fixture project's vendor at the PHPUnit the adapter
 * tests run against: tests/fixtures/phpunit-<N>/vendor for STRAIN_FIXTURE_PHPUNIT=<N>, the tool's
 * own vendor when the variable is unset. Every subprocess that loads the fixture project (worker,
 * adapter scenarios) follows the link; the tool's own suite keeps running on the tool's PHPUnit.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

(static function (): void {
    $fail = static function (string $message): never {
        fwrite(STDERR, "tests/bootstrap.php: $message\n");
        exit(1);
    };

    $major = getenv('STRAIN_FIXTURE_PHPUNIT');
    if ($major === false || $major === '') {
        $target = '../../../vendor';
    } else {
        if (!in_array($major, array_map('strval', \Strain\Tests\Support\FixturePhpunit::MAJORS), true)) {
            $fail(sprintf(
                'STRAIN_FIXTURE_PHPUNIT=%s is not one of %s (or unset for the tool\'s own vendor)',
                $major,
                implode(', ', \Strain\Tests\Support\FixturePhpunit::MAJORS),
            ));
        }
        $target = '../phpunit-' . $major . '/vendor';
        if (!is_file(__DIR__ . '/fixtures/phpunit-' . $major . '/vendor/autoload.php')) {
            $fail(sprintf(
                "the fixture vendor for PHPUnit %s is not installed; install it with\n"
                . "    ./dev composer install --working-dir=tests/fixtures/phpunit-%s",
                $major,
                $major,
            ));
        }
    }

    $link = __DIR__ . '/fixtures/project/vendor';
    if (is_link($link) && readlink($link) === $target) {
        return;
    }
    if (file_exists($link) && !is_link($link)) {
        $fail("$link exists and is not a symlink; remove it so the bootstrap can link the chosen vendor");
    }
    // A new link renamed over the old one, so a concurrent run never sees the fixture without a vendor.
    $tmp = $link . '.' . getmypid() . '.tmp';
    @unlink($tmp);
    if (!symlink($target, $tmp) || !rename($tmp, $link)) {
        @unlink($tmp);
        $fail("cannot link $link to $target");
    }
})();
