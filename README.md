# php-strain

Fast mutation testing for PHP: all mutants are embedded in the code as switches
and a warm process is forked per mutant. Mutators come from Infection, used as
a library.

## Known limitations

- The warm-up leaves out tests recorded as slower than 1 s (and tests in classes
  whose own overhead is over 1 s). If such a test depends on another test
  without declaring it (`#[Depends]` / `@depends`), it fails in the mutants'
  children whatever the mutant, and the mutants covered only by it are reported
  `killed` although nothing killed them. The check with no mutant active does
  not catch this (it runs all selected tests in order in one process), and
  neither does `--check-warm` (warm and cold runs agree). Declare such
  dependencies. A fix (checking each left-out test alone in its own process)
  is not decided yet.

## Development

No local PHP is needed; run everything through the Docker wrapper:

    ./dev composer install
    ./dev vendor/bin/phpunit

## Licenses

- `infection/infection` 0.35.16: BSD-3-Clause (checked with `composer licenses`)
