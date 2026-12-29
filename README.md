# php-strain

[![Tests](https://github.com/mesour/php-strain/actions/workflows/tests.yml/badge.svg)](https://github.com/mesour/php-strain/actions/workflows/tests.yml)

Mutation testing for PHP projects tested with PHPUnit. It uses Infection's mutators and reads Infection's
configuration file (`infection.json5`); Infection 0.35.16 is a library dependency, not a separate tool you run.

It runs a mutant differently from Infection:

- Infection writes each mutant to a file and starts a new PHPUnit process for it.
- php-strain compiles all mutants into the source code at once, each behind a switch. It runs the test suite once
  to record which tests reach which mutant and how long they take. Then it builds the suite in one process, warms it
  up and forks that process once per mutant, with only that mutant switched on, running only the tests that reach it.

The mutants, the scores and the JSON report follow Infection's definitions. On seven public libraries, 98.9 % of the
14,634 mutants both tools have got the same state (94.2 % to 99.8 % per library); every difference is listed in
[docs/benchmarks/2026-12-public-libraries.md](docs/benchmarks/2026-12-public-libraries.md). Some mutants are not run at all (see
Unsupported mutants), and Known limitations lists where the results can differ.

## Status

Early, version 0.x. No version has been released or tagged yet. Expect changes to output and behaviour.

## Requirements

- PHP 8.3 or later, with the `pcntl` and `posix` extensions. Without them the run stops with exit code 3 and names
  the missing extension.
- Linux or macOS. Windows is not supported (PHP has no `pcntl` there). The tool has been tested only on Linux,
  in Docker. It has never been run natively on macOS.
- The project installs its dependencies with Composer into `vendor/` (the default `vendor-dir`).
- PHPUnit, installed in the project:

| PHPUnit | supported versions | PHP that PHPUnit needs | tested with |
|---|---|---|---|
| 10 | 10.5 | 8.1 or later (php-strain needs 8.3) | 10.5.67 on PHP 8.3 and 8.4 |
| 11 | 11.5 | 8.2 or later (php-strain needs 8.3) | 11.5.58 on PHP 8.3 and 8.4 |
| 12 | every 12.x | 8.3 or later | 12.5.50 on PHP 8.3 and 8.4; the adapter tests also ran once against 12.0.10 |
| 13 | 13.5 and later 13.x | 8.4.1 or later | 13.5.5 on PHP 8.4 |

Other versions (9 and older, 10.0–10.4, 11.0–11.4, 13.0–13.4, 14) are refused with exit code 3, for example:
`PHPUnit 13.4.3 is not supported; php-strain supports PHPUnit 10.5, 11.5, 12, 13.5.`

## Installation

The intended command is:

    composer require --dev mesour/php-strain

The package is not published on Packagist yet, so that command does not work today. Until it is, clone the
repository (https://github.com/mesour/php-strain), for example to `/path/to/php-strain`, and use the clone in one
of two ways.

**Install the clone into the project** with a Composer `path` repository:

    composer config repositories.php-strain '{"type": "path", "url": "/path/to/php-strain", "options": {"symlink": false}}'
    composer config allow-plugins.infection/extension-installer false
    composer require --dev mesour/php-strain:@dev

A symlinked install (the `path` repository's default, without `"symlink": false`) works too, also when the clone
has no `vendor/` of its own.

The second `composer config` line is needed because Infection depends on the `infection/extension-installer`
Composer plugin. php-strain does not use that plugin. Without the setting, an interactive `composer require` asks
whether to allow the plugin, and a non-interactive one stops with "infection/extension-installer contains a Composer
plugin which is blocked by your allow-plugins config".

**Or run the clone without installing it into the project.** Install the clone's own dependencies, then run its
`bin/strain` from the project's directory:

    cd /path/to/php-strain && composer install
    cd /path/to/your-project && php /path/to/php-strain/bin/strain

This way the tool's dependencies stay in the clone. The worker processes load only php-strain's runtime classes
and the project's own `vendor/autoload.php`.

Installed as a dependency, php-strain brings Infection 0.35.16 (an exact version), `nikic/php-parser` ^5.7,
`colinodell/json5` and `symfony/finder`. Composer must be able to install these next to the project's own
packages. If it cannot, `composer require` fails with "Your requirements could not be resolved". This happens, for
example, when the project requires `nikic/php-parser` ^4 or an `infection/infection` other than 0.35.16.

## First run

php-strain reads `infection.json5` (or `infection.json5.dist`, `infection.json`, `infection.json.dist`) from the
current directory. A minimal one:

```json5
{
    "source": {
        "directories": ["src"],
    },
    "mutators": {
        "@default": true,
    },
}
```

PHPUnit's configuration is `phpunit.xml` or `phpunit.xml.dist` in the same directory (see `phpUnit.configDir`
below). Run from the project root:

    vendor/bin/strain --threads=max

The output for a small example project, one class with two tested methods out of three, on PHPUnit 11.5:

```
M......

9 mutants counted
  6 killed, 1 escaped, 0 timed out, 0 errors, 2 not covered
  2 unsupported:
    2 x shape
  0 out-of-reach

Mutation Score Indicator (MSI):   66.67% (precise 66.67%)
Mutation Code Coverage:           77.78% (precise 77.78%)
Covered Code MSI:                 85.71% (precise 85.71%)
(precise counting in parentheses)
```

The first line is progress, one character per mutant run, in the order the children finish: `.` killed,
`M` escaped, `T` timed out, `E` error. It goes to stderr, and `--no-progress` turns it off.

What the project prints while the mutants run never reaches this output: PHP's display and log of errors (where
`display_errors` and `log_errors` send them when no `error_log` is set), `error_log()`, the tests' own writes to
`STDOUT` and `STDERR`, and the output of processes the tests start. The mutation phase runs with its standard
streams on `/dev/null`, in the process that builds the suite and runs the warm-up and in every child, and the tool
reports over a channel of its own. So the output is the same on every PHP configuration. The streams stay open: a
test may write to them as in PHPUnit's own run. An `error_log` file you configure gets PHP's log as usual.
php-strain changes one PHP setting, `opcache.enable_cli=0`, in the processes it starts. Otherwise the recording run,
the mutation phase and PHPUnit's own run see the same settings, for example the same `ini_get('error_log')`.

An `exit()` or a fatal error with no mutant active (in the bootstrap or the warm-up) is named, the fatal error with
its message (its first line), file and line; the project's own shutdown functions still run. So is a fatal error after
the tests ran, before the result was written (for example out of memory while the recording is written):
`Recording run failed: the PHP process ended before the recording was complete (a fatal error after the tests ran).
Fatal error: …`. A recording run or mutation phase that ends with no word of its own (for example a fatal error in a
shutdown function of the project after the result was written) is named by its exit code, `The recording run ended
with exit code 255 without a message of its own.`, followed for the recording run by the last lines (at most 20) of
what it printed on its stdout. A fatal error of `bin/strain` itself ends the run with exit code 2 and
`php-strain failed: Fatal error: …`. A recording run or mutation phase that is
killed by a signal ends with exit code 2 and says so, for example `The mutation run was ended by signal 9`. The
recording run's output (its stderr, including what the project printed there) is shown only when the recording run
fails.

To see what survived, add `--show-mutations` (the absolute path is shortened here):

```
Escaped mutant: /path/to/project/src/Price.php:12 [GreaterThanOrEqualTo]
--- Original
+++ New
@@ @@
-        if ($count >= 10) {
+        if ($count > 10) {
```

Before any mutant runs, the whole suite must pass with no mutant active, as in Infection's initial test run. If a
test fails, the run stops with exit code 2:

```
Baseline tests failed:
  Example\Tests\PriceTest::testSmallOrder (fail)
```

## How a run works

1. **Compile.** Each source file is parsed and Infection's mutators are applied. Each file is written twice into
   the work directory (`tmpDir`): a variant that records which mutation points and statements run, and a variant
   that carries every mutant behind a switch. Nothing is written next to the sources. The compiled files are kept
   between runs, and a source file is compiled again only when it, the mutator settings or the compiler's format version
   change.
2. **Record.** The suite runs once over the recording variants, in one process. php-strain notes, per test, which
   mutants it reaches and how long it takes. The run must pass the way PHPUnit's run would. That includes the
   configuration's `failOn*` settings, its PHPUnit baseline and its deprecation triggers. Risky tests and warnings
   also fail it, unless `phpunit.xml` sets `failOnRisky` or `failOnWarning` itself, because Infection adds both
   settings when they are missing. Tests that cannot run in that process (*fallback tests*, see below) are recorded
   after the others, each through the project's own PHPUnit in a process of its own.
3. **Mutate.** One process builds the suite and runs it once as a warm-up, which loads the code. It then forks one
   child per mutant, up to `--threads` at a time. A child switches its mutant on and runs only the tests that reach
   it, with their declared dependencies, in the recorded order within each class. The classes run cheapest
   first (shortest recorded time), except when a selected test depends on a test in another class: then the
   recorded order of the classes is kept. The first test that fails ends the child.
   - The warm-up leaves out slow tests. Those tests are checked separately (see Known limitations).
   - A test that does not pass its check with no mutant active moves to the fallback run, and the run goes on (see
     below).
   - A mutant's time limit is five times the recorded time of its tests and their classes' own overhead, plus
     1 s, but at most `timeout` (10 s by default). The limit is enforced with an alarm in whole seconds.
   - With two or more threads, a mutant that timed out although its tests fit in the limit runs once more at the
     end, alone, unless it had the processor for its whole limit. Only that second result is reported.
   - The warm-up can hide a mutant: a static cache it filled means that the code which fills it never runs again, or
     changes nothing any more. So every mutant that escaped is decided once more in a process where no test ran before:
     by its own tests, and when it escapes there too and only one test runs it, by all tests of that test's class, since
     code that runs once per process is recorded for the first test that needs it only. When it does not escape, the same tests run there with
     no mutant too, and only when they pass does that state count. The summary says how many states changed that way
     (`Decided without the warm-up: N mutants`). `--no-warm` leaves this step out.
   - Fallback tests (tests the shared process cannot run, see below) come after the others: only a mutant that its
     other tests let escape runs them, one PHPUnit process per test class, one class after another, until a test
     fails.

## Configuration

These keys of `infection.json5` are read. Relative paths are resolved against the directory of the configuration
file, which is taken as the project directory.

| key | meaning in php-strain |
|---|---|
| `source.directories`, `source.excludes` | the PHP files to mutate, collected the way Infection 0.35.16 collects them (Symfony Finder `exclude()` and `notPath()`) |
| `phpUnit.configDir` | directory of `phpunit.xml` (or `phpunit.xml.dist`); default: the project directory |
| `mutators` | passed to Infection's own resolver: profiles such as `@default`, per-mutator settings, `ignore`, `ignoreSourceCodeByRegex`, `global-ignore`, `global-ignoreSourceCodeByRegex`. Infection's `@infection-ignore-all` annotations work too. Default: `{"@default": true}` |
| `timeout` | the upper limit of a mutant's time limit, in seconds; default 10 |
| `threads` | number of parallel children, a positive integer or `"max"`; default 1 |
| `minMsi`, `minCoveredMsi` | minimum scores; below them the exit code is 1 |
| `tmpDir` | work directory; default `<system temp>/strain/<sha1 of the project directory>` |
| `logs.json` | where to write the JSON report |
| `$schema`, `testFramework` | accepted and not used. Only PHPUnit is supported, and `testFramework` is not checked |

Any other key is ignored, with a warning on stderr. The run goes on. For example:

```
Warning: Unsupported configuration key "logs.text" is ignored
Warning: Unsupported configuration key "testFrameworkOptions" is ignored
```

So `logs.text`, `logs.html`, `logs.summary`, `logs.github` and the other loggers, `phpUnit.customPath`,
`bootstrap`, `initialTestsPhpOptions`, `testFrameworkOptions` and Infection's other settings have no effect.

The configuration file must be in the project's root directory, next to `vendor/`. See Known limitations.

## Command-line options

| option | meaning |
|---|---|
| `--configuration=FILE` | the configuration file; default: the first of the four names above in the current directory |
| `--threads=N`, `--threads=max` | parallel children. Overrides `threads`. `max` counts the CPUs listed in `/proc/cpuinfo` (or by `nproc`, on macOS `sysctl -n hw.ncpu`), not a container's CPU limit |
| `--min-msi=N`, `--min-covered-msi=N` | minimum scores, 0 to 100. They override `minMsi` and `minCoveredMsi` |
| `--filter=PATHS` | mutate only the source files whose absolute path contains one of the comma-separated strings |
| `--show-mutations` | print the diff of every escaped mutant before the summary |
| `--no-progress` | no progress characters |
| `--precise` | count only the "precise" states (see below); the summary then has no values in parentheses |
| `--log-json=FILE` | write the JSON report there. Overrides `logs.json`; a relative path is taken from the current directory |
| `--tmp-dir=DIR` | the work directory. Overrides `tmpDir` |
| `--no-warm` | no warm-up: the main process builds the suite and runs no test, so every child runs its tests in a process where no test ran before. Nothing is checked in this mode, so no test moves to the fallback run while the mutants run (see Known limitations) |
| `--check-warm` | after the normal run, run every mutant again without the warm-up and compare the states. Prints `Warm and cold runs agree on every mutant.` or lists the mutants that differ (exit code 1). Cannot be combined with `--no-warm` |
| `--fallback=PATTERN` | run the tests whose `Class::method` (without the data set) the regular expression PATTERN matches in the fallback run, with the tests that depend on them. PATTERN has no delimiters, as `preg_match()` takes it between them. Can be given more than once |
| `--fallback-all` | run every test in the fallback run |
| `--fallback-record=test`, `--fallback-record=class` | how the recording run runs the fallback tests: one PHPUnit process per test (`test`, the default) or per test class (`class`) |
| `--show-fallback` | name every test in the fallback run and every excluded test, with its reason |

Options take their value after `=` (`--threads=4`, not `--threads 4`). An unknown option, a positional argument or
a malformed value stops the run with exit code 3, for example:

```
Unknown or malformed option --bogus
Usage: strain [--configuration=FILE] [--threads=N|max] [--min-msi=N] [--min-covered-msi=N] [--filter=PATHS] [--show-mutations] [--no-progress] [--precise] [--log-json=FILE] [--tmp-dir=DIR] [--no-warm] [--check-warm] [--fallback=PATTERN]... [--fallback-all] [--fallback-record=test|class] [--show-fallback]
```

Infection's other options do not exist here. There is no `--git-diff-filter` or other git-based selection, no
`--only-covered`, no `--skip-initial-tests` and no coverage options.

## Exit codes

| code | meaning |
|---|---|
| 0 | the run finished and no minimum was missed |
| 1 | the MSI or the covered code MSI is below the required minimum, or `--check-warm` found differences. The summary and the JSON report are still written |
| 2 | the tests failed with no mutant active (`Baseline tests failed:` and the tests), a check of left-out tests failed, a step of the tool failed, the recording run or the mutation phase ended early (an `exit()`, a fatal error, a signal, an exit code of its own), or `bin/strain` itself ended with a fatal error. No scores are reported |
| 3 | a missing extension, an invalid configuration file or command line (an invalid `--fallback` pattern included), no configuration file, no `vendor/autoload.php` next to the configuration file, no source files to mutate, `phpunit.xml` not found, an unsupported PHPUnit version or a refused part of the suite (see below), php-strain installed under a path with a line break or a NUL byte (no ini file can name its prepend file), or a work directory or report file that cannot be written |

## Reading the output

Every mutant ends in one of seven states:

| state | in the summary | meaning |
|---|---|---|
| `killed` | killed | a test failed with the mutant switched on. A child that ends without a verdict counts as killed too, for example a fatal error or `exit()` in the code under test (Infection reports a fatal error as an error) |
| `escaped` | escaped | the tests that reach the mutant all passed |
| `timeout` | timed out | the mutant's tests did not finish within its time limit |
| `error` | errors | the child was killed by a signal php-strain did not send (for example the system's out-of-memory killer), or its status was lost |
| `uncovered` | not covered | no test reaches the mutant |
| `unsupported` | unsupported | the mutant cannot be written as a switch; it is never run and not counted. The reason is listed (see below) |
| `out-of-reach` | out-of-reach | the mutant's code ran only outside of tests during the recording, while files were loaded, in a data provider or in a class-level hook, and no test reached it. It is never run and not counted |

The scores are computed as in Infection, over the counted mutants (killed, escaped, timed out, errors, not covered):

- MSI = (killed + timed out + errors) / counted
- Mutation Code Coverage = (counted − not covered) / counted
- Covered Code MSI = (killed + timed out + errors) / (counted − not covered)

Infection also counts the mutants php-strain reports as `unsupported`, so its scores for the same code can differ
from php-strain's.

**Precise counting.** The recording notes, for each statement, whether it ran. Sometimes a statement ran but the
mutated part inside it never did. An example is the second operand of an `&&` that the tests never evaluate. By
default, such a mutant is `escaped` without running. With precise counting it is `uncovered`. On the benchmark
project this concerned two mutants: Infection reported them as escaped with PCOV coverage and as uncovered with
Xdebug coverage.
The default summary shows both sets of scores, precise in parentheses. `--precise` uses only the precise states,
also in the JSON report.

**Other lines in the summary.** `N ignored by ignoreSourceCodeByRegex (not generated)` counts mutants that Infection
would skip because of `ignoreSourceCodeByRegex`. `N file(s) skipped by the compiler` lists files that could not be
parsed or read, and their mutants are not counted.

**Fallback run.** When the recording put tests in the fallback run or excluded some, one line before the mutation
phase counts them by reason, the reason with most tests first. The summary counts the mutants whose state a fallback
run gave. For example, on php-strain's fixture project with `phpunit.fallback-mutate.xml`
(`--threads=2 --no-progress --filter=MixedSubject.php`):

```
Fallback run: 7 tests (process isolation: 7)

12 mutants counted
  9 killed, 2 escaped, 1 timed out, 0 errors, 0 not covered
  6 unsupported:
    6 x shape
  3 out-of-reach
Decided in the fallback run: 6 mutants

Mutation Score Indicator (MSI):   83.33% (precise 83.33%)
Mutation Code Coverage:          100.00% (precise 100.00%)
Covered Code MSI:                 83.33% (precise 83.33%)
(precise counting in parentheses)
```

`--show-fallback` names each test after that line, `  fallback: <test> (<reason>)` or `  excluded: <file> (<reason>)`.
A test the mutation phase moves to the fallback run is named when it moves (see Known limitations). The work
directory's `fallback.json` holds all of them, those the mutation phase moved included, and the ids of the mutants a
fallback run decided (the ids of the work directory's `cache/manifest.json`); without a result of the mutation phase
it has no `mutants`. On the fixture project with `phpunit.warm.xml`, where one test moves:

```json
{
    "tests": {
        "Fixture\\TestsWarm\\WarmTest::testAddRegistersOnce": "fails when run again in the same process"
    },
    "excluded": {},
    "mutants": [
        65537
    ]
}
```

**JSON report** (`logs.json` or `--log-json`). It has the shape of Infection's `logs.json`: a `stats` object and the
lists `escaped`, `timeouted`, `killed`, `errored` and `uncovered`. Each entry has `mutator.mutatorName`,
`mutator.originalFilePath`, `mutator.originalStartLine` and `diff`. `skippedCount` is `unsupported` plus
`out-of-reach`. `syntaxErrorCount` and `killedByStaticAnalysisCount` are always 0. There is no other report format.

### Unsupported mutants

All of Infection's mutators are used. A mutant is `unsupported` when it cannot be placed behind a switch. The
reasons are:

- `shape`, for an expression: the expression must stay a variable (it is assigned to, incremented or
  decremented, passed or bound by reference, used in `isset()`, `unset()`, `empty()`, `global` or on the left of
  `??`, or it is a `foreach` subject iterated by reference or a `foreach` target); it continues a `?->` chain; it
  sits directly inside an interpolated string or backticks; or the mutation does not give an expression.
- `shape`, for a statement: the statement is not in a statement list (for example an `elseif`, `catch` or
  `finally` part), it is a declaration (class, function, `use`, `namespace`, `declare`, `__halt_compiler`), it
  contains a label, or the mutation gives a declaration. Anything that is neither an expression nor a statement
  (for example an array item) is `shape` too.
- `const-context`: the mutation is inside a constant expression: a constant, a property or parameter default, an
  attribute, an enum case, a `static` variable, `declare`, or `break N`/`continue N`.
- `unmatched` and `rewrite-failed`: the compiler could not place the mutant, or the rewritten file did not pass
  `php -l`.

Some mutators are unsupported by construction, because the node they change is never an expression or a
statement in a statement list:

- `ArrayItem` (an array item);
- `Catch_` (a `catch` clause), `Finally_` (a `finally` clause), `ElseIfNegation` (an `elseif` clause).

Others were only seen as unsupported, on a probe file and on the benchmark project below:

- method visibility: `PublicVisibility`, `ProtectedVisibility`;
- spreads in arrays: `SpreadOneItem`, `SpreadRemoval`.

Others are unsupported only in some positions:

- `IncrementInteger`, `DecrementInteger`, `TrueValue`, `FalseValue`, `OneZeroFloat` and `ArrayItemRemoval` in
  constant expressions;
- `NullSafeMethodCall` inside a longer `?->` chain;
- the `Unwrap*` mutators on a call passed as an argument that may be taken by reference.

On the benchmark project, 12 % of all mutants (9,291 of 77,489) were unsupported, most of them `PublicVisibility`
(6,182) and `ArrayItem` (2,173).

## Performance

Everything in this section but its last part is about the shared process. The fallback run is much slower, see
**The fallback run** at the end of the section.

php-strain is not faster everywhere, and by how much depends on the project: from about 21× faster on a module of one
private project to no faster than Infection on one public library.

### Public libraries

Seven public libraries, measured in December 2026 against Infection 0.35.16: medians of three alternating runs, wall
time. Rows with † are at commit `5815335`, the others at `9f2683e`, before timed-out mutants were re-run less often.
The machine was an Apple M4 laptop with Docker Desktop (10 CPUs, 9.7 GiB).

| library | processes | Infection | php-strain | php-strain is |
|---|---|---|---|---|
| paragonie/constant_time_encoding † | 4 | 48.7 s | 34.7 s | 1.4× faster |
| paragonie/constant_time_encoding * | 1 | 192.1 s | 119.2 s | 1.6× faster |
| moneyphp/money * | 4 | 20.2 s | 4.7 s | 4.3× faster |
| moneyphp/money * | 1 | 46.9 s | 9.0 s | 5.2× faster |
| brick/math | 4 | 270.7 s | 49.9 s | 5.4× faster |
| markuspoerschke/iCal | 4 | 8.2 s | 3.1 s | 2.6× faster |
| markuspoerschke/iCal | 1 | 25.1 s | 4.3 s | 5.8× faster |
| coduo/php-matcher * | 4 | 35.4 s | 21.6 s | 1.6× faster |
| coduo/php-matcher * | 1 | 111.2 s | 70.7 s | 1.6× faster |
| CuyZ/Valinor † | 4 | 222.4 s | 92.3 s | 2.4× faster |
| giggsey/libphonenumber-for-php † | 4 | 345.9 s | 349.5 s | **1.01× slower** |

- Rows with \* were measured while other containers ran on the machine, so they are less certain.
- The tools did not do the same work: php-strain does not run the mutants it does not support, between 76 and 1,263
  per library.
- CPU time, peak memory, every single run and the conditions are in
  [docs/benchmarks/2026-12-public-libraries.md](docs/benchmarks/2026-12-public-libraries.md#performance).

### One private project

The rest of this section is about one private project (a PHP 8.4 application tested with PHPUnit 11.5.53), measured in
December 2026 against Infection 0.35.16 with the same `@default` mutators. The machine was a laptop (Apple M4,
10 cores) running Docker Desktop, with a VM of 10 CPUs and 9.7 GiB. Other containers were running on the same
Docker during the measurement. Infection ran in the most favourable of the set-ups tried (the differences between
them were within noise): PCOV for its initial coverage run only, and no Xdebug. php-strain's times include
compiling with a cold cache; Infection's include its initial coverage run. Nothing is claimed about other projects.
**The times of this project are from before every escaped mutant was decided again without the warm-up** (see How a run works), which
makes a run longer. By how much against these times is not known: they have not been measured again.
No whole-run memory or CPU totals were measured for either tool here. The full report, in Czech, is
[docs/benchmarks/2026-12-private-project.md](docs/benchmarks/2026-12-private-project.md).

**One module: 65 source files, 299 tests.** Each tool ran three times, alternating, each run in a fresh container.
The table gives the medians:

| processes | Infection | php-strain | ratio |
|---|---|---|---|
| 1 | 131.18 s | 6.33 s | 20.7× |
| 9 | 56.16 s | 3.53 s | 15.9× |

- The two tools did not do the same work. Infection started 1,578 mutant processes; php-strain forked 1,369
  children, 209 fewer. Of the mutants Infection generated, 248 are `unsupported` in php-strain, covered or not.
  Per mutant run, the ratios are 18.0× and 13.8×.
- Both tools produced 2,161 common mutants that php-strain counts. Their states agreed on all of them
  (100.00 %).
- This module was measured before two later changes, the separate checks of left-out tests and the re-run of
  timed-out mutants, and was not measured again after them.

**The full unit suite: 1,642 source files, 77,489 mutants, 7,038 tests, 9 processes.** There is no ratio for the
whole suite, because Infection never finished:

- In the first attempt, Infection ran out of memory at its 512 MiB limit after 2,604.61 s.
- In the second, with no memory limit, the process was killed after 2,356.94 s, most likely by the VM's
  out-of-memory killer.
- The report gives a lower bound of 1.69×, against php-strain's 1,390.44 s (the median of three runs). Both
  figures are from the code before the cheaper recording run was added.
- Two later runs of php-strain, with the re-run of every timed-out mutant that fits in its limit, took 966.15 s
  and 1,021.16 s. Dividing the time of Infection's second, unfinished run (2,356.94 s) by
  these gives 2.3–2.4×. This ratio was computed for this README and is not in the report. It is a lower bound,
  because Infection did not finish, and the runs were taken on different days under different load.

**Cost of re-running timed-out mutants**, on the full suite with 9 processes:

- These figures are from before a mutant that used its limit as CPU time was no longer re-run, which leaves out most
  endless loops.
- In the two measured runs, the mutation phase grew by about 124–172 s. About 100 s of that are the re-runs (104 s and
  99 s), mostly 41 real endless loops that waited for a 2 s alarm twice. The rest of the growth is unexplained.
- Those two runs could show neither a benefit nor its absence, because the state of the first attempt was not
  stored. The only evidence from them is a sampled lower bound of 0, at least 3–4, and 0 mutants whose state the
  re-run changed (run by run).
- A later traced run, of the mutation phase only, showed a benefit. Of 89 re-run mutants, 46 ended in another
  state: 45 `escaped`, which finished alone in 0.14–0.56 s, and 1 `killed`, which took 1.53 s and ended at the
  memory limit. The first attempts of the 45 timed out while other children were alive. The cause is not
  established: they used only 0.13–0.43 s of CPU in 2–4 s, so the processes were waiting on something that was
  not measured. The first attempt of the 46th used its whole limit as CPU time (2.00 s in 2.02 s). The 89
  re-runs took 109.3 s in all.

**The fallback run**, on the same module (299 tests), with every test in the fallback run (`--fallback-all`), so
that every one of the 1,369 mutants run was decided there. Each configuration ran three times; the table gives the
medians. php-strain was slower than Infection in every run:

| processes | Infection | php-strain `--fallback-all` | ratio |
|---|---|---|---|
| 1 | 131.18 s | 462.04 s | 3.5× slower |
| 9 | 56.16 s | 170.26 s | 3.0× slower |

- Infection was not measured again: its figures are from an earlier day, when the machine was under lower load.
  The same shared run of php-strain took 7.25 s and 17.57 s on the day of this measurement, against the medians
  of 3.53 s and 6.33 s above, so the fallback figures are pessimistic by an amount that was not measured.
- Each fallback run starts PHP and PHPUnit and builds the whole suite: in the recording run a fallback test took a
  median of 0.78 s (9 processes), and the mutation phase started roughly 1,800 PHPUnit processes.
- `--fallback-record=class` made the recording run considerably cheaper (2.4–10× in three paired runs, for example
  13.58 s against 3.12 s with 9 processes). The mutation phase did not change by more than the load did, and the
  total stayed slower than Infection either way: the fastest run with it took 85.46 s (9 processes) and 216.23 s
  (1 process).
- Every mutant got the same state as in the shared run (all 2,453 mutants of the module compared, run or decided without a
  run, in every run, with either recording granularity), and the states agreed with Infection's on all 2,161 common mutants.

## What is refused or handled specially, per PHPUnit version

php-strain runs the tests inside its own process, the *shared process*. Tests it cannot run there the way PHPUnit
runs them are *fallback tests*: they run in the *fallback run*, through the project's own `vendor/bin/phpunit` in a
new process over the compiled sources, both in the recording run, which notes what they reach, and in the mutation
phase. A mutant gets the same state whichever way its tests run, but in the cases Known limitations lists (code
outside of tests, an isolated test killed from outside or ended by its own alarm).

**What runs in the fallback run, and why.** Each fallback test has a reason, which the output counts (see Reading
the output) and `recording.json` keeps under `fallback`:

- `process isolation`: PHPUnit runs the test in a process of its own (`processIsolation="true"`,
  `#[RunInSeparateProcess]`, `#[RunTestsInSeparateProcesses]`, `#[RunClassInSeparateProcess]` up to PHPUnit 12, and
  the annotations up to 11), so it may rely on starting from a fresh process.
- `#[Repeat]`, `#[Retry]`: PHPUnit 13 runs the test more than once and decides by all its runs.
- `depends on a fallback test`: in the shared process PHPUnit would skip it, as the test it depends on does not run
  there.
- `selected by --fallback`, `--fallback-all`: you chose it (see Choosing tests below).
- `shared process not usable: …`: the shared process cannot run the suite at all, because an extension of the
  configuration requires code coverage collection, which php-strain does not do (see below). Every test of the suite
  runs in the fallback run, with this one reason, which names the extensions. Nothing runs in the shared process
  then: there is no warm-up and no check. PHPUnit collects coverage in every fallback run, as in its own run, which
  needs a coverage driver (PCOV, Xdebug) as its own run does; each run writes its PHP report into the work directory,
  never where the configuration's `<coverage>` says.
- `fails when run again in the same process`, `skipped when run again after the warm-up`, `fails its check without a
  mutant`: the mutation phase moved the test there, because it did not pass its check with no mutant active (see Known
  limitations).

| | 10.5 | 11.5 | 12 | 13.5+ |
|---|---|---|---|---|
| PHPT tests | excluded | excluded | excluded | excluded |
| PHPUnit extensions (`<extensions>`, a PHAR extension directory) | run in process | run in process | run in process | run in process |
| an extension that requires code coverage collection | whole suite fallback | whole suite fallback | whole suite fallback | whole suite fallback |
| `processIsolation="true"`, `#[RunInSeparateProcess]`, `#[RunTestsInSeparateProcesses]` (and the annotations up to 11) | fallback | fallback | fallback | fallback |
| `#[RunClassInSeparateProcess]` | fallback | fallback | fallback | runs in process, as PHPUnit 13 does |
| `#[Repeat]`, `#[Retry]` | ignored, as PHPUnit 10–12 ignore them | ignored | ignored | fallback (each data set is a test) |
| a test that depends on a fallback test (`#[Depends]`) | fallback | fallback | fallback | fallback |
| a test that does not pass its check with no mutant active in the mutation phase | moved to fallback | moved to fallback | moved to fallback | moved to fallback |

**How a mutant is decided there.** A mutant is decided by its shared tests first, in a child of the warm process as
usual: `killed`, `timeout` and `error` there are final. Only when those tests let it escape do its fallback tests
run: one PHPUnit process per test class (the class's fallback tests that reach the mutant, with the tests they depend
on), one class after another, cheapest first, until one fails (`killed`); when all pass, the mutant has `escaped`. A
mutant that only fallback tests reach runs them right away. The state is the one the same tests give in the shared
process, but in the cases Known limitations lists (code outside of tests, an isolated test killed from outside or
ended by its own alarm). That holds also when a mutant makes PHPUnit's own process of a fallback run end by a
signal, as it does for a child of the warm process: a crash is `killed`, and a SIGKILL that php-strain did not send
(for example the system's out-of-memory killer's) is `error`.

**What it costs.** Every fallback run is a new PHP and PHPUnit process, with the bootstrap and the building of the
whole suite (data providers included): typically a few hundred milliseconds each, where a child of the warm process
takes milliseconds. Each takes one of the `--threads` slots. The fallback run does not have the speed of the shared
process: on one module of one private project run wholly in the fallback run (`--fallback-all`), php-strain was
about 3× slower than Infection, see Performance.

- The recording run starts one PHPUnit process per fallback test (each data set is a test), `--threads` of them at a
  time, after the other tests; a fallback test runs together with the tests it depends on. Everything such a process
  reaches counts for its test, also what its bootstrap and data providers reach, as the process ran for that test
  alone. The time of the test is the time of its whole process, PHP's and PHPUnit's start included. A fallback test
  that fails with no mutant active fails the recording run with exit code 2, as any other test does.
- The mutation phase starts one PHPUnit process per class of fallback tests for every mutant that gets that far. Its
  time limit follows the same rule as a child's, from the recorded time of the class's fallback tests, which includes
  the start of their processes: five times that plus 1 s, at most `timeout`. At the limit the whole process group is
  killed, PHPUnit's own children for isolated tests and whatever a test started included (but a process that put
  itself into a session or process group of its own, such as a daemonizing server), and the mutant has timed out;
  with two or more threads, a class that timed out although it fits in its limit runs once more at the end, alone.
- Should php-strain itself be gone by then (killed, or out of memory), each PHP process of a fallback run ends itself
  by an alarm 5 s past the limit, where the `pcntl` extension is loaded. A suite that replaces or cancels that alarm
  (its own `pcntl_alarm()` or SIGALRM handler, PHPUnit's `enforceTimeLimit` with php-invoker) takes this bound away.
- A fallback run that cannot say what its tests did (for example a test of the recording that PHPUnit no longer
  finds) ends the run with exit code 2 and a message naming the files with PHPUnit's output.

**Choosing tests.** `--fallback=PATTERN` puts the tests whose `Class::method` (without the data set) the regular
expression PATTERN matches in the fallback run, with the tests that depend on them; give it once per pattern. Use it
for tests that pass in PHPUnit's own run but not in a process that ran other tests before them, so that they need not
first fail their check in the mutation phase. `--fallback-all` puts every test there, the slowest way; it can be
combined with `--no-warm`, which then changes nothing. `--fallback-record=class` makes the recording run start one
PHPUnit process per class of fallback tests instead of one per test. Each test of the class then counts as reaching
everything its class's process reached, and gets an equal share of the process's time, so in the mutation phase the
class's fallback tests run for more mutants; php-strain's own tests found the same states both ways. With
`--fallback-all`, or a suite the shared process cannot run, and more than 200 tests recorded one by one, a line after
`Fallback run:` starting with `Hint:` suggests `--fallback-record=class`.

For example, on php-strain's fixture project with `phpunit.fallback-mutate.xml`, a suite with seven isolated tests
(the `Fallback run:` lines and the summary go to stdout, the progress line to stderr):

```
$ php /path/to/php-strain/bin/strain --threads=2 --filter=MixedSubject.php '--fallback=SharedTest::testAdd$' --show-fallback
Fallback run: 8 tests (process isolation: 7, selected by --fallback: 1)
  fallback: Fixture\TestsFallbackMutate\IsolatedClassTest::testAdd (process isolation)
  fallback: Fixture\TestsFallbackMutate\IsolatedClassTest::testIsNegative (process isolation)
  fallback: Fixture\TestsFallbackMutate\IsolatedClassTest::testTwice (process isolation)
  fallback: Fixture\TestsFallbackMutate\IsolatedClassTest::testCountdown (process isolation)
  fallback: Fixture\TestsFallbackMutate\IsolatedClassTest::testPrevious (process isolation)
  fallback: Fixture\TestsFallbackMutate\IsolatedMethodTest::testIsNegativeAtZero (process isolation)
  fallback: Fixture\TestsFallbackMutate\IsolatedMethodTest::testTwice (process isolation)
  fallback: Fixture\TestsFallbackMutate\SharedTest::testAdd (selected by --fallback)
...M..M....T

12 mutants counted
  9 killed, 2 escaped, 1 timed out, 0 errors, 0 not covered
  6 unsupported:
    6 x shape
  3 out-of-reach
Decided in the fallback run: 7 mutants

Mutation Score Indicator (MSI):   83.33% (precise 83.33%)
Mutation Code Coverage:          100.00% (precise 100.00%)
Covered Code MSI:                 83.33% (precise 83.33%)
(precise counting in parentheses)
```

A pattern that is not a valid regular expression stops the run with exit code 3 before any work:

```
The --fallback pattern SharedTest::( is not a valid regular expression: Compilation failed: missing closing parenthesis at offset 13.
```

**Code outside of tests.** Mutants in code that only a bootstrap script or a data provider reaches stay
`out-of-reach`, also when the tests around them are fallback tests: every PHPUnit process runs that code again while
it starts, outside of any test. What it reaches there counts for no fallback test, the probes of the non-precise mode
too (the recording keeps them as `outsideProbes`, from one PHPUnit process that lists the tests and runs none, and
from php-strain's own process). The class-level hooks (`setUpBeforeClass()`, `tearDownAfterClass()`) of a class with
tests in php-strain's process run there, outside of any test, so what they reach is `out-of-reach` too, also for the
class's fallback tests. Those of a class whose tests all are fallback tests run only in that class's fallback runs, so
what they reach is run and decided by them.

**PHPT tests are excluded.** PHPT tests take no part in mutation testing: PHPUnit starts the process of a PHPT test
with `-d auto_prepend_file=`, so it cannot be made to run the compiled sources, and it would pass with any mutant.
They are not run; `recording.json` lists them under `excluded` with that reason, the output counts them, and a mutant
only they reach is `uncovered` (the path shortened):

```
Fallback run: 0 tests; 1 tests excluded (PHPT: 1)
  excluded: /path/to/project/tests-fallback/phpt/triple.phpt (PHPT: runs in a process that cannot see mutants)
```

**PHP settings of fallback processes.** A fallback process reads the same ini files as the workers (`php.ini`,
`PHPRC`, `PHP_INI_SCAN_DIR`, which it inherits) and gets the one setting php-strain starts every worker with,
`opcache.enable_cli=0`; so do the children PHPUnit starts for isolated tests. Two settings differ from PHPUnit's own
run there: `PHP_INI_SCAN_DIR` gets one more directory, php-strain's, whose ini file sets `auto_prepend_file` to
php-strain's prepend file (the project's own `auto_prepend_file` is still loaded, right after it). So in a fallback
process `ini_get('auto_prepend_file')` names php-strain's file and `php_ini_scanned_files()` lists one more file. The
`-d` settings of `php -d … vendor/bin/strain` reach neither the workers nor the fallback processes: PHP gives no list
of the `-d` values a process was started with. Put a setting the tests need into an ini file, for example in a
directory added to `PHP_INI_SCAN_DIR`. A fallback process gets the environment the worker was started with, as
PHPUnit's own run does; what the bootstrap or the tests in php-strain's process change with `putenv()` does not reach
it.

**What still ends with exit code 3.** Of the test suite: a PHPUnit version other than those under Requirements and
a test that is neither a test case nor a PHPT test; anything else the shared process cannot run goes to the fallback
run instead. Of the run: an invalid `--fallback` pattern or `--fallback-record` value and the other cases under Exit
codes (a missing `pcntl` or `posix` extension, an invalid or missing configuration file, no `vendor/autoload.php`
next to it, and so on).

PHPUnit extensions are bootstrapped as PHPUnit bootstraps them, with their parameters, after the bootstrap scripts
(on PHPUnit 10.5, as there, also after the test suite is loaded, so a test file cannot use what an extension
declares); PHARs in the configuration's extension directory are loaded first, as PHPUnit loads them. An extension that cannot
be loaded or bootstrapped is a PHPUnit test runner warning, as in PHPUnit's own run. The extensions see the events
of the run:

- the start events PHPUnit's test runner emits before the first test (`TestRunner\Started`, `TestSuite\Sorted`,
  `TestRunner\ExecutionStarted`), once, in the process that builds the suite: the recording run, and in the
  mutation phase the main process, before its warm-up;
- the events of every test, in the process that runs it: each mutant's process inherits the extensions, with their
  state, from the main process;
- the end events (`TestRunner\ExecutionFinished`, `TestRunner\Finished`), once, when the recording run or the
  mutation phase's main process is done; never in a mutant's process.

php-strain runs the classes of the suite one by one, so the `TestSuite\Started` and `TestSuite\Finished` events of
the suites above the test classes (the configuration's and each `<testsuite>`) are not emitted, nor are
`Application\Started` and `Application\Finished`. What an extension asks of PHPUnit's output (`replaceOutput()`,
`replaceProgressOutput()`, `replaceResultOutput()`) changes nothing, because php-strain prints none of PHPUnit's
output, and whatever an extension prints is discarded. php-strain collects no code coverage, so a suite with an
extension that requires its collection runs wholly in the fallback run (see above), and the one line before the
mutation phase names the reason, for example on php-strain's fixture project with `phpunit.extension-coverage.xml`:

```
Fallback run: 3 tests (shared process not usable: the PHPUnit extension Fixture\Extension\RequiresCoverage, which requires code coverage collection; the PHPUnit extension Fixture\Extension\AlsoRequiresCoverage, which requires code coverage collection: 3)
```

These parts of the configuration are honoured as PHPUnit honours them:

- the test suites and their filters (groups, includes, excludes);
- the bootstrap scripts and the `<php>` settings;
- the `failOn*` and `doNotFailOn*` settings, the PHPUnit baseline, deprecation triggers and the issue filters of
  `<source>`;
- the execution order and `diffContext`.

Logging, code coverage and output settings (`<logging>`, `<coverage>`, colours, testdox, printers) have no effect.
The adapter discards PHPUnit's output. A fallback run writes none of the configuration's logs and coverage reports
either, and no result cache or other test run history into the project: PHPUnit gets `--no-logging` and
`--no-coverage`, and `--do-not-cache-result` (PHPUnit 10.5 to 12) or a cache directory inside php-strain's work
directory (PHPUnit 13, which deprecates `--do-not-cache-result`). Its own JUnit log and, where an extension requires
code coverage collection, its PHP coverage report go to the work directory.

When PHPUnit's own run would fail because of the configuration or the suite, the recording run fails too, with
exit code 2. Some cases where this matters:

- PHPUnit 10.5 has no deprecation triggers. A configuration that declares them fails PHPUnit's schema validation,
  so the recording run fails as well.
- On PHPUnit 11.5 with `failOnPhpunitDeprecation="true"`, doc-comment metadata (`@depends`, `@dataProvider`, …)
  makes PHPUnit report a deprecation and fail its run. php-strain's recording run fails the same way. Use
  attributes instead.
- `<phpunit timeout="…">` is not a valid attribute on any PHPUnit version. PHPUnit fails its run on the validation
  warning, and so does php-strain. Per-mutant time limits come from php-strain's own `timeout`, see above.
- Invalid data providers (and on 13 invalid attributes), `failOnEmptyTestSuite` with no tests, and on 13 an
  unusable cache directory all fail the recording run, as they fail PHPUnit's.
- PHPUnit 13 only: deprecation filters, issue trigger resolvers, `ignoreUndefinedTriggers` and the per-trigger
  `failOn…Deprecation` settings are honoured.
- Random order (`executionOrder="random"`): the mutation phase reuses the seed of the recording run, so both runs
  order the tests the same way.

## Known limitations

- **The configuration file must be in the project root.** php-strain takes the directory of the configuration
  file as the project directory and loads `<that directory>/vendor/autoload.php`. With `--configuration` pointing
  to a file elsewhere, the run stops with exit code 3 before any work:

  ```
  /path/to/elsewhere/vendor/autoload.php was not found: the configuration file must be in the project root, next to vendor/ (a custom Composer vendor-dir is not supported).
  ```

- **A custom Composer `vendor-dir` is not supported**, for the same reason: the project's autoloader must be
  `vendor/autoload.php`. Without it the run stops with the same message.
- **Dependencies are shared with the project.** Installed as a dependency, php-strain needs Infection 0.35.16
  exactly and `nikic/php-parser` ^5.7 next to the project's own packages, see Installation. Their autoloaded
  functions and polyfills (for example `thecodingmachine/safe` and the Symfony polyfills) are visible to the
  project's tests, as with any development tool installed in the same `vendor/`. Running the tool from a separate
  clone avoids both.
- **Fallback tests are slow.** The recording run starts a PHPUnit process for every fallback test (or, with
  `--fallback-record=class`, for every class of them), and the mutation phase one for every class of fallback tests
  of every mutant that reaches them and survives its other tests, see above. A suite with a PHPUnit extension that
  requires code coverage collection, and a run with `--fallback-all`, run wholly in fallback runs; the former collect
  coverage in each. Run wholly that way, one module of one private project took about 3× as long as with Infection
  (see Performance).
- **The coverage report of a fallback run is untested with a coverage driver.** For a suite whose PHPUnit extension
  requires code coverage collection, each fallback run asks PHPUnit for a PHP coverage report in the work directory
  (`--coverage-php`). That path has never been run with a coverage driver (PCOV, Xdebug) loaded.
- **Very large selections (not measured).** A fallback run names its tests in one `--filter` pattern on PHPUnit's
  command line. A class with several hundred data sets with long names, all reaching one mutant, may exceed the
  size limit of a pattern or of a command line. The run then ends with exit code 2; such a mutant never gets a state
  from it.
- **PHPT tests are excluded.** They are not run, and a mutant only they reach is `uncovered`.
- **Memory.** The recording run's worker holds the recording (the mutation points and probes every test reached) in
  memory until it writes it at the end, and the mutation phase's worker reads it whole, so on a large suite the
  workers need much more memory than the suite alone. On the public libraries of the validation, brick/math (whose
  plain suite peaks below 100 MB) ran out at 128M and at 256M; it, Valinor and libphonenumber-for-php needed
  `memory_limit=512M`. The workers run with the `memory_limit` of PHP's ini files, as the tests do, and `-d` does not
  reach them: raise it in an ini file (see "PHP settings of fallback processes"). A worker that runs out of memory
  says so, with that advice. `bin/strain` itself raises its own limit to 1536M when it is lower, as Composer does.
- **`-d` settings do not reach the tests.** `php -d … vendor/bin/strain` passes its `-d` settings to no worker and no
  fallback process; use an ini file.
- **The report descriptor.** The mutation phase reports over descriptor 9. When one of the descriptors 0 to 8 is free
  as it starts, it also keeps one copy of it there, for a write when no descriptor is free; when php-strain was
  started with descriptors 3 to 8 all open, it keeps none, and a message it has to write once the tests have used up
  every descriptor can be lost (the run still ends with exit code 2, and says `The mutation run ended with exit code 2
  without a message of its own.`). The tests in php-strain's own process inherit
  descriptor 9 and the copy (a fallback run's processes get neither). A test that writes to either without opening it
  writes into php-strain's output.
- **Code outside of tests.** Mutants in code that runs only while files load, in data providers or in class-level
  hooks of a class with tests in php-strain's process are `out-of-reach`: they are not run and not counted. The
  class-level hooks of a class whose tests all are fallback tests run only in its fallback runs, so what they reach
  is run and decided there, and a mutant that only they reach may be `escaped` where it would be `out-of-reach` (or
  `uncovered`) without process isolation.
- **Code reached both outside of tests and by a fallback test.** A mutant that the bootstrap, a data provider or a
  class-level hook run in php-strain's process reaches stays `out-of-reach` even when a fallback test's body reaches
  it too: a fallback test's process reaches both, and what is reached outside of tests is left out of it. In the
  non-precise mode a probe hit both ways counts as not hit by the fallback test, so such a mutant that no test reaches
  is `uncovered`, not `escaped`.
- **Daemonizing processes outlive a fallback run.** At its limit, and when it ends, a fallback run's whole process
  group is killed. A process a test started that put itself into a session or process group of its own (a
  daemonizing server) is not in it and keeps running.
- **An isolated test killed from outside reads `killed`.** A test in PHPUnit's child process for an isolated test
  that is killed from outside (for example out of memory) is a failed test to PHPUnit, so the mutant is `killed`,
  where the shared process reports `error`.
- **An isolated test ended by its own alarm reads `killed`.** PHPUnit reports a test in its child process for an
  isolated test that an alarm of the test's own ends as failed, so the mutant is `killed`, where the shared process
  reports `timeout`.
- **Some mutants are `unsupported`**, see above. Infection counts them, so its scores can be lower or higher than
  php-strain's for the same code.
- **Baselined issues on continuation lines.** Take a statement that spans several lines in a mutated source file.
  An issue (a deprecation, a warning) raised on one of its later lines is reported on the statement's first line,
  because the compiled variants keep only the first line of every statement. Such an issue in PHPUnit's baseline
  file does not match, the test counts as warned, and the recording run fails with exit code 2. This never gives a
  wrong mutant state.
- **Coverage metadata is not used.** Infection picks a mutant's tests from PHPUnit's code coverage, so `@covers`,
  `#[CoversClass]` and `@codeCoverageIgnore` narrow them: a test that runs the code without declaring it is not used.
  php-strain runs every test that reached the mutant, whatever it declares. On a project with such metadata it reports
  mutants as `killed` that Infection reports as `escaped` or `uncovered`.
- **State shared by tests.** A mutant that escaped is decided again without the warm-up (see How a run works), but it can
  still be `escaped` where Infection says `killed`: when only a test that the recording did not see running it detects
  it (looked for only in the class of a mutant's single recorded test), when its tests need another class's test that
  they do not declare, or when a data provider or the bootstrap filled the static cache already, before any mutant is
  active. An example of the last: a provider calls `Zero::get()`, which keeps its result in a static variable, so a
  mutant in the code that computes it never runs in a test. An isolated test's own process does not help there: what is
  reached outside of tests is not recorded for it (see Code outside of tests).
- **Warnings PHP gives while it compiles a mutant.** php-strain compiles a file once, with all its mutants, before any
  test runs. A mutant whose only effect is such a warning (`break` → `continue` inside a `switch`) is `escaped`, where
  Infection, which compiles it during the tests, reports `killed`.
- **Orders that need a test run history** (`defects`, `duration`) follow PHPUnit's first run without a history. A
  project with a recorded history gets another order from PHPUnit itself.
- **Children end without PHP's shutdown.** A child ends right after its verdict, so destructors of objects that
  live until the end of the process and `register_shutdown_function()` callbacks do not run in it. A mutant that
  breaks only such code escapes.
- **Shared external resources.** There are no hooks around the fork, for example to open a database connection
  per child. Children run in parallel, so tests that share a database, files or other outside state can interfere
  with each other when `--threads` is above 1.
- **The recording run is a single process.** On large suites it takes a large share of the total time. On the
  benchmark project's full suite it took 249–266 s of 831–1021 s in total.
- **Tests left out of the warm-up.** The warm-up leaves out tests recorded as slower than 1 s, tests in classes
  whose own overhead is over 1 s, and tests that depend on either. Before the mutants are trusted, the tests are
  checked with no mutant active:
  - every left-out test that some mutant runs is checked on its own, with its declared dependencies, the way a
    mutant covered only by it runs it;
  - the other selected tests are checked together in one shared check after the warm-up.

  A test that fails or is skipped in a check, or ends the check's process (an `exit()`, a fatal error such as
  `Cannot redeclare class` of a test that declares a class with `eval()` and so cannot run twice in a process), moves
  to the fallback run, with the tests that depend on it, and the run goes on. Its reason is `fails when run again in
  the same process`, `skipped when run again after the warm-up` or `ends the process when run again after the
  warm-up` (the shared check), or `fails its check without a mutant` or `ends the process in its check without a
  mutant` (a check of its own), and each moved test is named on the output:

  ```
  Moved to the fallback run: Fixture\TestsWarm\WarmTest::testAddRegistersOnce (fails when run again in the same process)
  ```

  It is recorded in a PHPUnit process of its own with no mutant active and written into `recording.json` as a
  fallback test, and `fallback.json` names it with its reason. Every mutant whose tests change that way is decided
  again from the start, and no mutant's state is reported before every check has ended. A moved test that fails or is
  skipped in its own PHPUnit process too ends the run with exit code 2, writes no results and names the test. Most
  likely it depends on another test without declaring it: declare the dependency (`#[Depends]` / `@depends`) and run
  again, or name it with `--fallback` so that it runs in the fallback run from the start. When every test of a class
  moves this way, a mutant that only its class-level hooks reach stays `out-of-reach`, as the recording saw the hooks
  run outside of tests in php-strain's process, where the same class with process isolation would run and decide it
  in its fallback runs. After a test ended the shared check's process, the shared check runs again, in a new child,
  for its tests that did not move. At most 20 tests move to the fallback run because they ended a check's process; a
  21st ends the run, named with its fatal error. A check that ends without naming its tests (it runs out of its time,
  or its process ends outside of any test, for example in a class-level hook, or without a word, for example killed
  by a signal) or in which PHPUnit reports a test runner issue still ends the run with exit code 2; the message names
  the fatal error the process ended with, when there was one:

  ```
  Mutation run failed: RuntimeException: With no mutant active, tests fail when run again in a child after the warm-up (the process ended while they ran, outside of any test: Fatal error: Cannot redeclare class Example\Declared …), although they passed in the recording run. …
  ```
- **When the checks run.** The checks start at the beginning of the mutation phase, at most threads − 1 at a time:
  with two or more threads, one slot stays with the mutants. With `--threads=1` they run one after another before
  any mutant. On a project with long left-out tests, the first mutants run while the checks load the machine.
- **What a passed check covers.** It covers a test run on its own. A mutant that selects it together with other
  tests runs a subset of the recorded order, and a hidden dependency between the tests of that subset can still
  give a wrong state.
- **`--no-warm` checks nothing.** No test moves to the fallback run then, and a test that depends on another test
  without declaring it can give wrong states, for example `killed` for a mutant nothing killed.
- **Timeouts while other children run.** A mutant can time out while other children are alive although it
  finishes alone well within its limit. The cause is not established. With two threads or more, a mutant that
  timed out although its recorded tests fit in its limit runs once more at the very end of the mutation phase,
  alone (no other child alive), with the same limit, and only that second result is reported. There are exceptions:
  - nothing is re-run with `--threads=1`;
  - a mutant whose tests alone were recorded as longer than its limit (tests over the cap) is not re-run and stays
    `timeout`;
  - a mutant that used at least 90 % of its limit (in whole seconds, rounded up) as CPU time, and three times what its
    tests were recorded to take, is not re-run and stays `timeout`: nothing held it up. Most endless loops are like
    that. Now and then one is not: a mutant that would just finish alone, for example by running out of memory, can stay
    `timeout` instead of `killed`, as other processes make the same work take more CPU time. Both count as detected;
  - the re-runs run one after another, so an endless loop that is re-run (one that sleeps, or one on a heavily loaded
    machine) waits for its limit twice.

  For the measured cost and benefit, see Performance.
- **Mutants near their time limit.** The limit comes from the recorded test times, so a mutant whose tests run
  close to the limit can end `killed` in one run and `timeout` in another. The same is true of Infection.
- **No other modes.** There is no git-diff filtering, no report format besides the console summary and the JSON
  report, and no test framework other than PHPUnit.

## Development

No local PHP is needed. Run everything through the Docker wrapper:

    ./dev composer install
    ./dev vendor/bin/phpunit

The adapter and CLI tests boot the fixture project's PHPUnit in subprocesses. To run them against every PHPUnit
major the container's PHP allows (10.5, 11.5, 12.5 and 13.5 on PHP 8.4; 13 needs PHP 8.4.1), and on PHP 8.3 in a
second image:

    ./dev bin/test-matrix
    STRAIN_PHP=8.3 ./dev bin/test-matrix

`bin/test-matrix 12` runs one major. `STRAIN_FIXTURE_PHPUNIT=12 ./dev vendor/bin/phpunit` runs the whole suite
with the fixture on PHPUnit 12.

The image's PHP has no php.ini (errors are displayed on stdout); CI's setup-php installs `php.ini-production` (errors
are logged to stderr). `STRAIN_INI=production` runs any of these commands with the image's `php.ini-production`, for
example `STRAIN_INI=production ./dev bin/test-matrix`. CI runs the suite under both.

`tests/Cli/InstalledPackageTest.php` installs the working tree into temporary projects with Composer, one for each
PHPUnit major, and needs network access. When Composer reports that it is offline, the test is skipped.

The benchmark scripts are in `bench/`, see [bench/README.md](bench/README.md).

## Licences

- php-strain: BSD-3-Clause, see `LICENSE`.
- Runtime dependencies (`composer licenses --no-dev`): BSD-3-Clause (Infection 0.35.16 and its packages,
  `nikic/php-parser`, `sebastian/diff`, `marc-mabe/php-enum`, `sanmai/di-container`), MIT (`colinodell/json5`,
  the Symfony components and polyfills, `thecodingmachine/safe`, `webmozart/assert` and others) and Apache-2.0
  (`sanmai/duoclock`, `sanmai/later`, `sanmai/pipeline`).
