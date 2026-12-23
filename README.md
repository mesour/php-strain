# php-strain

Fast mutation testing for PHP: all mutants are embedded in the code as switches
and a warm process is forked per mutant. Mutators come from Infection, used as
a library.

## Known limitations

- The warm-up leaves out tests recorded as slower than 1 s (and tests in classes
  whose own overhead is over 1 s). Before trusting the mutants, every left-out
  test that some mutant runs is checked on its own, with no mutant active and
  with its declared dependencies, the way a mutant covered only by it runs it
  (the other selected tests are checked together after the warm-up). These
  checks start at the beginning of the mutation phase, up to jobs − 1 at a
  time. If one fails, the run ends with exit code 2, writes no results and
  names the test: it most likely depends on another test without declaring
  it, so declare the dependency (`#[Depends]` / `@depends`) and run again.
- With `--no-warm` nothing is checked. A test that depends on another test
  without declaring it can then give wrong states (for example `killed` for a
  mutant nothing killed).

## Development

No local PHP is needed; run everything through the Docker wrapper:

    ./dev composer install
    ./dev vendor/bin/phpunit

## Licenses

- `infection/infection` 0.35.16: BSD-3-Clause (checked with `composer licenses`)
