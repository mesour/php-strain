<?php

declare(strict_types=1);

namespace Fixture\TestsIsolation;

// Appends "<pid> <memory_limit> <opcache.enable_cli>" to the file the environment variable STRAIN_FIXTURE_INI_LOG names, if set, so a
// test can tell which PHP settings the process running an isolated test had.
final class IniLog
{
    public static function write(): void
    {
        $log = getenv('STRAIN_FIXTURE_INI_LOG');
        if (is_string($log) && $log !== '') {
            file_put_contents($log, getmypid() . ' ' . ini_get('memory_limit') . ' ' . var_export(ini_get('opcache.enable_cli'), true) . "\n", FILE_APPEND | LOCK_EX);
        }
    }
}
