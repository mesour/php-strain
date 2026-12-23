<?php

declare(strict_types=1);

namespace Fixture\Echoing;

use PHPUnit\Event\Code\IssueTrigger\IssueTrigger;
use PHPUnit\Runner\DeprecationFilter;
use PHPUnit\Runner\IssueTriggerResolver\Resolution;
use PHPUnit\Runner\IssueTriggerResolver\Resolver;

// Loaded by the autoloader of bootstrap-deprecation-filter.php when PHPUnit 13 (or the adapter) looks the class up.
echo "EchoingFilter.php loaded\n";

/** A deprecation filter that prints when it is made, and ignores nothing. */
final class EchoingFilter implements DeprecationFilter
{
    public function __construct()
    {
        echo "EchoingFilter made\n";
    }

    public function ignores(string $message, string $file, int $line, IssueTrigger $trigger): bool
    {
        return false;
    }
}

/** An issue trigger resolver that prints when it is made, and resolves nothing (PHPUnit's own resolution then). */
final class EchoingResolver implements Resolver
{
    public function __construct()
    {
        echo "EchoingResolver made\n";
    }

    public function resolve(array $trace, string $message): ?Resolution
    {
        return null;
    }
}
