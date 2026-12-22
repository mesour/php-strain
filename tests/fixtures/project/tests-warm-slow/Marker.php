<?php

declare(strict_types=1);

namespace Fixture\TestsWarmSlow;

/** Leaves `<name>.<pid>.<parent pid>` in FIXTURE_WARM_MARKERS, so a test can tell which process ran what. */
final class Marker
{
    public static function note(string $name): void
    {
        $dir = getenv('FIXTURE_WARM_MARKERS');
        if ($dir !== false && $dir !== '') {
            touch(sprintf('%s/%s.%d.%d', $dir, $name, getmypid(), posix_getppid()));
        }
    }
}
