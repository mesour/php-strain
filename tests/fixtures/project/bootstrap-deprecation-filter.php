<?php

declare(strict_types=1);

// Classes for <deprecationFilters> and <issueTriggerResolvers> (PHPUnit 13), declared before PHPUnit configures them.
// Only configurations for PHPUnit 13 load this file: the interfaces do not exist on older majors.
namespace Fixture;

use PHPUnit\Event\Code\IssueTrigger\IssueTrigger;
use PHPUnit\Runner\DeprecationFilter;
use PHPUnit\Runner\IssueTriggerResolver\Resolution;
use PHPUnit\Runner\IssueTriggerResolver\Resolver;

require __DIR__ . '/bootstrap.php';

// Classes that print when loaded and made (Fixture\Echoing\*), loaded only when looked up.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Fixture\\Echoing\\')) {
        require_once __DIR__ . '/tests-deprecation-filter/support/EchoingFilter.php';
    }
});

/** Ignores the deprecations whose message holds "known". */
final class KnownDeprecationFilter implements DeprecationFilter
{
    public function ignores(string $message, string $file, int $line, IssueTrigger $trigger): bool
    {
        return str_contains($message, 'known');
    }
}

/** Resolves no caller and no callee: every userland deprecation then has an unknown trigger. */
final class UnknownTriggerResolver implements Resolver
{
    public function resolve(array $trace, string $message): ?Resolution
    {
        return new Resolution(null, null);
    }
}

/** Implements neither interface. */
final class NotAFilter
{
}
