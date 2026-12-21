# Benchmark against Infection

Measures php-strain and Infection on a copy of a project, in the same container with the same mount,
and compares their results mutant by mutant. Results for klivo-cms are in
`docs/benchmarks/2026-12-klivo-cms.md`.

## Files

- `Dockerfile` – the bench image: a PHP image with every extension the project's tests need
  (`BASE`), plus Xdebug for Infection's coverage run and `pcntl` for php-strain when missing.
  Xdebug is loaded but off (`xdebug.mode=off`); only Infection's run turns it on with
  `XDEBUG_MODE=coverage`.
- `run.sh <project copy> <infection.json5> <threads>` – runs both tools `RUNS` times (default 3),
  alternating between them, each run in a fresh container, prints every run's wall time and the
  median of each tool, then compares the reports of the last runs. Options are in the script header.
- `compare.php <infection.json> <strain.json> [<strain manifest.json>]` – the comparison.
- `phases.php <infection.json5> <threads> <tmp dir>` – php-strain's steps one by one with their times
  (run inside the bench container, from the project directory).

## How the tools are run

- The project copy is mounted read-only at `/project`, with empty tmpfs over `temp/` and `log/`
  (the project's tests write there). Neither tool can change the copy.
- Every run starts in a new container, so caches are cold: php-strain's `--tmp-dir` and Infection's
  `tmpDir` both point into the tmpfs `/work` (set `"tmpDir": "/work/infection"` in the benchmark's
  `infection.json5`).
- Infection: `XDEBUG_MODE=coverage php infection.phar --threads=N --no-progress --no-interaction
  --logger-json=… --with-uncovered`. Its time includes the initial test run with coverage.
  `--with-uncovered` makes Infection list the mutants no test covers instead of not generating them,
  so both tools report the same set of mutants (php-strain always reports them).
- php-strain: `php bin/strain --threads=N --tmp-dir=/work/strain --log-json=… --no-progress`. Its time
  includes compiling with an empty cache, the record run and the mutation run.
- Times are wall times measured inside the container around the tool's command.

Build the image with the project's own PHP image as the base when its tests need extensions:

    docker build -t strain-bench --build-arg BASE=<project php image> bench
    INFECTION_PHAR=/path/to/infection.phar bench/run.sh /path/to/copy bench.json5 1

## Matching mutants

A mutant is identified by:

1. its file, relative to the project: each report's path prefix is found by aligning the ends of the
   paths of both reports, so `/project/src/A.php` and `/var/www/html/src/A.php` are the same file;
2. its line (`originalStartLine`);
3. its mutator (`mutatorName`);
4. its normalised diff: only the removed and added lines, each with whitespace collapsed. Infection's
   diff carries context lines and php-strain's carries `---`/`+++` headers; neither counts.

Mutants of the same file, line and mutator are paired by equal normalised diff first; those left over
(a mutation spanning several lines can be printed differently) are paired in report order.

Each report lists killed, escaped, timed out, errored and uncovered mutants, but neither lists the
mutants it skipped. php-strain's manifest (`<tmp-dir>/cache/manifest.json`, copied next to the reports
by `run.sh`) says which mutants php-strain generated but could not express as a runtime switch
(`unsupported`); with it the comparison separates Infection's mutants that php-strain skipped from
those it did not generate at all.

The comparison prints the mutants only in Infection, only in php-strain, the common ones, the state
agreement on the common ones (exact states: `killed`, `escaped`, `timeout`, `error`, `uncovered`) and
every difference as `file:line mutator infection→strain` (`none` for a missing side).
