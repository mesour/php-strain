<?php

declare(strict_types=1);

namespace Strain\Runtime;

/** The test suite uses PHPUnit features the in-process runner cannot run as PHPUnit would. */
final class UnsupportedSuite extends \RuntimeException
{
    /** @param list<string> $features one human-readable item each */
    public function __construct(public readonly array $features, ?string $message = null)
    {
        parent::__construct($message ?? (
            'The test suite uses PHPUnit features php-strain does not support: ' . implode('; ', $features)
            . '. Leave them out of the PHPUnit configuration used for mutation testing.'
        ));
    }

    /**
     * The project's PHPUnit is missing or of a major version the runtime does not support.
     *
     * @param string|null $version the full version, null when the project has no PHPUnit
     * @param list<int> $supported
     */
    public static function phpunitVersion(?string $version, array $supported): self
    {
        $majors = implode(', ', $supported);

        return $version === null
            ? new self(['PHPUnit'], "PHPUnit is not installed in the project; php-strain needs PHPUnit $majors.")
            : new self(["PHPUnit $version"], "PHPUnit $version is not supported; php-strain supports PHPUnit $majors.");
    }
}
