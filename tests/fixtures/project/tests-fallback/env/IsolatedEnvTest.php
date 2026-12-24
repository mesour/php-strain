<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackEnv;

use Fixture\Fallback\MixedSubject;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** See phpunit.fallback-env.xml. Only this test reaches twice(), and its mutants escape it. */
#[RunTestsInSeparateProcesses]
final class IsolatedEnvTest extends TestCase
{
    public function testTwiceWithoutTheVariableOfTheSharedTest(): void
    {
        self::assertFalse(getenv('FIXTURE_FALLBACK_ENV_SET'), 'the variable SharedEnvTest sets is in the environment');
        self::assertSame(0, (new MixedSubject())->twice(0));
    }
}
