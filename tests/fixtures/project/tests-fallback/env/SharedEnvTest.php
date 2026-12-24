<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackEnv;

use Fixture\Fallback\MixedSubject;
use PHPUnit\Framework\TestCase;

/** See phpunit.fallback-env.xml. */
final class SharedEnvTest extends TestCase
{
    public function testAddSettingAVariable(): void
    {
        putenv('FIXTURE_FALLBACK_ENV_SET=1');
        self::assertSame(5, (new MixedSubject())->add(2, 3));
    }
}
