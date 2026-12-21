# php-strain

Fast mutation testing for PHP: all mutants are embedded in the code as switches
and a warm process is forked per mutant. Mutators come from Infection, used as
a library.

## Development

No local PHP is needed; run everything through the Docker wrapper:

    ./dev composer install
    ./dev vendor/bin/phpunit

## Licenses

- `infection/infection` 0.35.16: BSD-3-Clause (checked with `composer licenses`)
