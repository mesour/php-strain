# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Nothing has been released yet; this section describes the tool as it stands, as the first release would ship it.

### Added

#### Mutation testing

- Mutation testing with Infection 0.35.16's mutators. All mutants are compiled into the sources behind switches.
  One recording run notes which tests reach which mutant. One warm process is forked per mutant and runs only the
  tests that reach it.
- Seven mutant states: `killed`, `escaped`, `timeout`, `error`, `uncovered`, `unsupported` and `out-of-reach`.
  The scores (MSI, Mutation Code Coverage, Covered Code MSI) are computed as in Infection, in a default and a
  precise counting.
- A warm-up that leaves out slow tests. Those tests are checked on their own with no mutant active before any
  results are trusted.
- A test that does not pass its check with no mutant active in the mutation phase (it fails, is skipped or ends the
  process when it runs again after the warm-up, or, left out of the warm-up, fails its own check or ends its process)
  moves to the fallback run (see below) with the tests that depend on it, is named on the output with its reason,
  and is recorded in a PHPUnit process of its own, which `recording.json` keeps. Every mutant whose tests change is decided again, and no state is
  reported before every check has ended. A moved test that does not pass in its own process either ends the run with
  exit code 2.
- A mutant that escaped is decided again in a process where no test ran before, as the warm-up can hide it (a static
  cache it filled, for example): by its own tests, then, when only one test runs it, by all tests of its class. The
  state counts only when those tests pass there with no mutant. The summary counts the states that changed that way.
- With two or more threads, a mutant that timed out although its recorded tests fit in its limit is re-run once,
  alone, at the end.
  A mutant that had the processor for its whole limit, as an endless loop does, is not re-run.
- The mutation phase reuses the recording run's random-order seed.

#### Command line and configuration

- `bin/strain` (`vendor/bin/strain` when installed with Composer). It reads Infection's configuration file:
  `source`, `phpUnit.configDir`, `mutators`, `timeout`, `threads`, `minMsi`, `minCoveredMsi`, `tmpDir`,
  `logs.json`. Any other key is ignored, with a warning.
- Command-line options `--configuration`, `--threads`, `--min-msi`, `--min-covered-msi`, `--filter`,
  `--show-mutations`, `--no-progress`, `--precise`, `--log-json`, `--tmp-dir`, `--no-warm` and `--check-warm`, and
  for the fallback run `--fallback=PATTERN` (repeatable: the tests whose `Class::method` a regular expression
  matches run in the fallback run; an invalid pattern exits with code 3), `--fallback-all` (every test does),
  `--fallback-record=test|class` (the recording run starts a PHPUnit process per fallback test, the default, or per
  class) and `--show-fallback` (names every fallback and excluded test with its reason).
- Exit codes 0 (ok), 1 (score below the minimum, or `--check-warm` found differences), 2 (tests failed with no
  mutant active, or a run failed or ended early) and 3 (environment, configuration or unsupported test suite).
- Installation as the Composer package `mesour/php-strain` (not yet published).
- A configuration file with no `vendor/autoload.php` next to it is refused with exit code 3 and a message.

#### PHPUnit

- Support for PHPUnit 10.5, 11.5, 12 and 13.5 or later, on PHP 8.3 or later with `pcntl` and `posix`. PHPUnit 13
  needs PHP 8.4.1.
- The recording run fails as PHPUnit's own run would fail: `failOn*` settings, the PHPUnit baseline, deprecation
  triggers, test runner issues, errors while the suite is built, and `failOnEmptyTestSuite`. On PHPUnit 13 also
  deprecation filters, issue trigger resolvers and the cache-directory check.
- PHPUnit extensions (`<extensions>`, PHARs in the extension directory) run in php-strain's process. They are
  bootstrapped as PHPUnit bootstraps them and see the run's start events once, before the first test, and its end
  events once, at the end of the recording run and of the mutation phase's main process. Their requests to replace
  PHPUnit's output are ignored, as php-strain prints none of it.
- PHPT tests take no part in mutation testing, because PHPUnit starts their processes with
  `-d auto_prepend_file=`. `recording.json` lists them under `excluded`, and a mutant only they reach is
  `uncovered`.

#### The fallback run

- Tests php-strain's process cannot run as PHPUnit runs them run through the project's own PHPUnit, in processes of
  their own: tests with process isolation (`processIsolation="true"`, `#[RunInSeparateProcess]`,
  `#[RunTestsInSeparateProcesses]`, `#[RunClassInSeparateProcess]` up to PHPUnit 12), with `#[Repeat]` or
  `#[Retry]` on PHPUnit 13, the tests that depend on them, the tests a `--fallback` pattern or `--fallback-all`
  selects and those the mutation phase moves there. `recording.json` names each one's reason (`fallback`).
- A suite with a PHPUnit extension that requires code coverage collection runs every test in the fallback run,
  where PHPUnit collects the coverage.
- The recording run runs each fallback test (or, with `--fallback-record=class`, each class of them) in a PHPUnit
  process of its own, `--threads` at a time, after the other tests.
- In the mutation phase, a mutant its other tests let escape is decided by its fallback tests, one PHPUnit process
  per test class, one class after another, each taking one of the `--threads` slots, with the same time limit rule
  and re-run of timed-out runs as other tests. A run that reaches its limit is killed with every process it started.
  Mutants that only a bootstrap script or a data provider reaches stay `out-of-reach`.
- Fallback runs use the recording run's random-order seed, start from the environment the worker was started with,
  and write no result cache or test run history into the project, and none of the logs or coverage reports the
  PHPUnit configuration names.
- Before the mutation phase one line counts the tests in the fallback run and the excluded ones by reason
  (`Fallback run: 7 tests (process isolation: 7)`), with a hint of `--fallback-record=class` when more than 200 tests
  were each recorded in a process of their own. The summary counts the mutants a fallback run decided (`Decided in
  the fallback run: 6 mutants`), and `fallback.json` in the work directory names the tests, the excluded ones and
  those the mutation phase moved included, with their reasons, and the ids of those mutants.

#### Output

- A console summary and a JSON report in the shape of Infection's `logs.json`.
- The mutation phase runs with its standard streams on `/dev/null` and reports over descriptor 9, which the
  fallback runs close before PHPUnit starts, with one copy below 9 for a write when no descriptor is free (none when
  descriptors 3 to 8 are all open at its start; such a write can then be lost).
  So nothing the project prints (PHP's display and log of errors, `error_log()`, the tests' writes to `STDOUT` and
  `STDERR`, subprocesses) reaches the output, on every PHP configuration. The tests keep the streams open, as in
  PHPUnit's own run, and PHP's configuration is the project's own in the recording run and the mutation phase (apart
  from `opcache.enable_cli=0`).
- An `exit()` or a fatal error with no mutant active is named, the fatal error with its message, file and line, and
  ends the run with exit code 2, also when a shutdown function of the project exits with another code; the
  project's own shutdown functions still run. A recording run or mutation phase ended by a signal is named (`The
  mutation run was ended by signal 9`, exit code 2).

### Known limitations

- Fallback tests (process isolation, `#[Repeat]`/`#[Retry]` on PHPUnit 13, tests moved there by their check or
  chosen with `--fallback` or `--fallback-all`) cost a new PHPUnit process per test in the recording run and per test
  class for every mutant they decide. On one module of one private project run wholly in the fallback run, php-strain
  was about 3× slower than Infection (see the README's Performance section). A suite with a PHPUnit extension that
  requires code coverage collection runs wholly in fallback runs, each collecting coverage.
- The `-d` settings of `php -d … bin/strain` reach neither the workers nor the fallback processes; ini files do.
- Tests in php-strain's own process inherit the report descriptor 9 and its copy, if any.
- Some mutants cannot be written as switches and are reported as `unsupported`. `ArrayItem`, `Catch_`, `Finally_`
  and `ElseIfNegation` are unsupported by construction. Method visibility and array spreads were only seen as
  unsupported in the measured project, and others are unsupported in some positions.
- Mutants in code that runs only while files load, in data providers or in class-level hooks of a class with tests
  in php-strain's process are `out-of-reach`, also when a fallback test reaches them too. The class-level hooks of a
  class whose tests all are fallback tests run in its fallback runs. When every test of a class moves to the
  fallback run in the mutation phase, a mutant only its class-level hooks reach stays `out-of-reach`, where process
  isolation of the class would decide it.
- A fallback test killed from outside in PHPUnit's isolated child, or ended by an alarm of its own, makes the mutant
  `killed`, where the shared process reports `error` or `timeout`.
- A process a fallback test started that put itself into a session or process group of its own outlives the run.
- The configuration file must be in the project root, and the project's autoloader must be `vendor/autoload.php`
  (a custom Composer `vendor-dir` is not supported).
- Tested only on Linux (in Docker); never run natively on macOS. Windows is not supported.
- See the "Known limitations" section of the README for the full list.
