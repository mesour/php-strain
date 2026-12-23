# php-strain

Fast mutation testing for PHP: all mutants are embedded in the code as switches
and a warm process is forked per mutant. Mutators come from Infection, used as
a library.

## Known limitations

- The warm-up leaves out tests recorded as slower than 1 s (and tests in classes
  whose own overhead is over 1 s). Before trusting the mutants, every left-out
  test that some mutant runs is checked on its own, with no mutant active and
  with its declared dependencies, the way a mutant covered only by it runs it;
  the other selected tests are checked together in one shared check of the
  warmed tests. If a test fails or is skipped when run on its own, the run ends
  with exit code 2, writes no results and names the test: it most likely
  depends on another test without declaring it, so declare the dependency
  (`#[Depends]` / `@depends`) and run again.
- The shared check and the single-test checks all start at the beginning of the
  mutation phase, at most jobs − 1 at a time (with two jobs or more one slot
  stays with the mutants); with `--jobs=1` they run one after another before
  any mutant.
- A passed check covers a test run on its own. A mutant that selects it
  together with other tests runs a subset of the recorded order, and a hidden
  dependency between the tests of that subset can still give a wrong state.
- With `--no-warm` nothing is checked. A test that depends on another test
  without declaring it can then give wrong states (for example `killed` for a
  mutant nothing killed).
- A mutant can time out because of what runs beside it (the load of the other
  children on the machine). With two jobs or more, a mutant that timed out
  although its recorded tests fit in its limit runs once more at the very end
  of the mutation phase, alone (no other child alive), with the same limit, and
  only that second result is reported. Nothing is re-run with `--jobs=1`, and a
  mutant whose tests alone were recorded as longer than its limit (tests over
  the 10 s cap) is not re-run and stays `timeout`. The re-runs run one after
  another and a real endless loop waits for its limit twice. On the klivo-cms
  unit suite (9 jobs, two measured runs) the total grew by about 120–170 s, of
  which about 100 s are the re-runs (mostly 41 endless loops waiting for a 2 s
  alarm twice) and the rest is unexplained; those two runs did
  not show a benefit. A later traced run did: 46 of 89 re-run mutants had timed
  out only because of the load (45 of them are in fact not detected by any
  test) and finished alone in well under a second.

## Development

No local PHP is needed; run everything through the Docker wrapper:

    ./dev composer install
    ./dev vendor/bin/phpunit

The adapter and CLI tests boot the fixture project's PHPUnit in subprocesses. To run them against
every PHPUnit major the container's PHP allows (10.5, 11.5, 12.5 and 13.5 on PHP 8.4; 13 needs
PHP 8.4.1), and on PHP 8.3 in a second image:

    ./dev bin/test-matrix
    STRAIN_PHP=8.3 ./dev bin/test-matrix

`bin/test-matrix 12` runs one major; `STRAIN_FIXTURE_PHPUNIT=12 ./dev vendor/bin/phpunit` runs the
whole suite with the fixture on PHPUnit 12.

## Licenses

- php-strain: BSD-3-Clause, see `LICENSE`
- `infection/infection` 0.35.16: BSD-3-Clause (checked with `composer licenses`)
