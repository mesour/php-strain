<?php

declare(strict_types=1);

namespace Strain\Runtime;

/** The test suite uses PHPUnit features the in-process runner cannot run as PHPUnit would. */
final class UnsupportedSuite extends \RuntimeException
{
    /** @param list<string> $features one human-readable item each */
    public function __construct(public readonly array $features)
    {
        parent::__construct(
            'The test suite uses PHPUnit features php-strain does not support: ' . implode('; ', $features)
            . '. Leave them out of the PHPUnit configuration used for mutation testing.',
        );
    }
}
