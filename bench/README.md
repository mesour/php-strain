# Benchmark against Infection

Measures php-strain and Infection on a copy of a project, in the same container with the same mount,
and compares their results mutant by mutant. Results for a private project (called acme-cms there, a stand-in name) are in
`docs/benchmarks/2026-12-private-project.md`.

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
- `same-run.php <dirA> <dirB> [--ignore=id,id,…]` – whether two php-strain runs did the same work; see
  below.
- `patch-times.php <recording.json> <times from recording.json>` – replaces the test and class times
  of a recording by those of another run (matched by key, keys on one side only are listed, exit 1),
  so a mutate step on it gets the other run's time limits and its states can be compared with
  `same-run.php` without mutants at the edge of their limit changing state.
- `fallback-run.sh <project copy> <infection.json5> <threads> <out dir> strain|steps|phases [options…]` – one
  php-strain run in a fresh container with its CPU time and memory, by step; `rusage.php` is its timing wrapper,
  `same-states.php` and `fallback-plan.php` read its outputs. See "Measuring the fallback run".
- `public/` – the comparison of states on pinned public libraries, see `public/README.md`.

## Comparing two php-strain runs

`same-run.php` takes two directories, each with the `manifest.json`, `recording.json` and `results.json`
of one run (copied from `<tmp dir>/cache`, e.g. after `phases.php`), and prints how many differ, with
the ids of at most 20 of each kind:

- tests whose recorded points differ (compared as sets), and points reached outside tests in one run only;
- the plan, built by `MutationPlan::build` from each run's own files, not precise and precise: per mutant
  the state decided up front, or the set of tests selected for it (durations, and so timeouts and the
  order of classes, do not count);
- the mutants' states in `results.json`.

Probes are compared only through the plan, so a probe no mutant's plan depends on may be missing from
one run. `--ignore` leaves the named mutants out of every comparison (as points of tests too), for
mutants known to change state between runs. Exit code 0: identical, 1: different, 2: a file is missing.

    php bench/same-run.php /bench/baseline/unit-1 /bench/baseline/unit-2 --ignore=123,456

## Measuring the fallback run

`fallback-run.sh` runs php-strain once in a fresh container, as `run.sh` does (the copy read-only at `/project`,
tmpfs over `temp/`, `log/` and `/work`, `XDEBUG_MODE=off`), and records its CPU time and memory:

    BENCH_IMAGE=strain-bench-pcov-noxdebug bench/fallback-run.sh <project copy> bench-automations.json5 9 <out>/fb-t9-1 strain --fallback-all
    BENCH_IMAGE=strain-bench-pcov-noxdebug bench/fallback-run.sh <project copy> bench-automations.json5 9 <out>/fbsteps-t9-1 steps --fallback-all
    BENCH_IMAGE=strain-bench-pcov-noxdebug bench/fallback-run.sh <project copy> bench-automations.json5 9 <out>/fbclass-t9-1 steps --fallback-all --fallback-record=class
    BENCH_IMAGE=strain-bench-pcov-noxdebug bench/fallback-run.sh <project copy> bench-automations.json5 9 <out>/shared-t9-1 strain
    BENCH_IMAGE=strain-bench-pcov-noxdebug bench/fallback-run.sh <project copy> bench-unit.json5 9 <out>/unit-1 phases

- Mode `strain` runs `php -d memory_limit=-1 bin/strain --configuration=<infection.json5> --threads=N
  --tmp-dir=/work/strain --log-json=<out>/strain.json --no-progress <options>`, the command of `run.sh`
  (`TOOLS=strain STRAIN_ARGS=--fallback-all`); its total is the headline time.
- Mode `steps` gives the phases. `phases.php` starts `record` without the fallback options, so this mode starts the
  three steps the way `bin/strain` does, each with `php -d opcache.enable_cli=0`:
  `bin/strain-compile <cache> <sources.txt> <settings.json>`; `bin/strain-worker record /project <phpunit.xml> <cache>
  --jobs=N --fallback-record=test|class [--fallback-all] [--fallback=PATTERN]...`; `bin/strain-worker mutate /project
  <phpunit.xml> <cache> --jobs=N --timeout=S --no-progress --report-fd=9`, with its standard streams on `/dev/null`
  and the report in `<out>/mutate.report`. `sources.txt`, `settings.json`, the `phpunit.xml` and the timeout come
  from the configuration as `bin/strain` derives them.
- Mode `phases` runs `phases.php` (no fallback options), for the whole suite.

Each step runs under `rusage.php`, which writes `rusage-<step>.json`: wall time, exit code and
`getrusage(RUSAGE_CHILDREN)`, the user and system CPU of every reaped descendant (the worker's children and the
fallback runs' PHPUnit processes included) and `ru_maxrss`, the largest single process, not the sum. The image has
no `/usr/bin/time`. Before the first and after every step, `cgroup.txt` gets the container cgroup's `cpu.stat`
(every process of the container, reaped or not), `memory.peak` (the sum of all processes plus tmpfs and page cache;
the cgroup is read-only in the container, so it cannot be reset and is cumulative over the steps),
`memory.current`, and the container's last PID (field 5 of `/proc/loadavg`), a counter of the processes started:
roughly one per fallback run. The run's `manifest.json`, `recording.json`, `results.json`,
`fallback-mutants.json` (and `fallback.json` in mode `strain`) are copied to `<out>`.

States are compared with `same-states.php`, which compares only `results.json` (by mutant id), for runs whose points
and plans differ by design, such as a fallback run against the shared run; `same-run.php` for runs that should be
the same work (the whole suite against a baseline); `compare.php` with Infection's JSON report and the run's
`strain.json` and `manifest.json` for agreement with Infection. `fallback-plan.php` counts the fallback classes per
mutant in a run's plan and the bounds on the PHPUnit processes of its mutation phase. Inside the bench image, with
the repository at `/strain` and the outputs at `/out`:

    php /strain/bench/same-states.php /out/shared-t9-1 /out/fb-t9-1 /out/fbsteps-t9-1 /out/fbclass-t9-1
    php -d memory_limit=-1 /strain/bench/same-run.php /out/baseline/unit-1 /out/unit-1
    php /strain/bench/compare.php /out/bench-automations-t9-infection.json /out/fb-t9-1/strain.json /out/fb-t9-1/manifest.json
    php /strain/bench/fallback-plan.php /out/fbsteps-t9-1 /out/fbclass-t9-1

The measurement of 24. 12. 2026 (`docs/benchmarks/2026-12-private-project.md`) ran with equivalent scripts that named its
paths and configuration directly, and compared states with a Python script doing what `same-states.php` does. The
committed copies were made generic afterwards and were checked for syntax only (`php -l`, `bash -n`), not run again.
One difference from what ran: `settings.json` is now encoded with `JSON_UNESCAPED_SLASHES`, as `bin/strain` writes it.

Since the mutation phase holds the mutants' states back while a check is open, the time "to the first result" of
`phases.php` is the end of the last check, not the warm-up plus the first mutant.

## Tracing timeouts and re-runs

A measurement aid, not a user feature (no option, no stable format): with `STRAIN_TRACE=<file>` in the
environment of the mutation run, the worker's parent appends one JSON object per line for every first
attempt of a mutant that timed out, every re-run, and every other first attempt whose wall time exceeded its
limit (the mutants an exact limit would turn into `timeout`). Fields: `id`, `attempt` (1, or 2 for the
re-run), `state`, `limit` (the plan's timeout), `recorded`, `wall` (seconds from fork to reap), `cpu` (user +
system seconds of the child), `maxrss` (KiB), `endedBy` (`alarm`, `deadline`, `exit` or `signal:<n>`;
`signal:9` also for a child that sent its verdict), `queued` (waits for a re-run), `alive` (other children
alive at its fork). Children never write it, a failed write is ignored, and without the variable nothing
is written.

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
  With `XDEBUG_MODE=coverage` (the default), Infection restarts itself through XdebugHandler with a
  temporary `php.ini` that comments Xdebug out (`PHPRC`, empty `PHP_INI_SCAN_DIR`) and hands that
  environment to its mutant processes, so they run without Xdebug even though they inherit
  `XDEBUG_MODE=coverage`. With `XDEBUG_MODE=off` and Xdebug installed, Infection does not restart
  ("You are running Infection with Xdebug enabled"), and Xdebug stays loaded, idle, in every process.
  For coverage through PCOV with no Xdebug anywhere, build an image without Xdebug:

      docker build -t strain-bench-pcov --build-arg BASE=<project php image> --build-arg PCOV=1 --build-arg XDEBUG=0 bench
      BENCH_IMAGE=strain-bench-pcov INFECTION_ARGS="--with-uncovered --initial-tests-php-options='-d pcov.enabled=1'" bench/run.sh …

  PCOV stays loaded but disabled (`pcov.enabled=0`) in the mutant processes.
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
4. its diff.

Mutants of the same file, line and mutator pair only when their diffs show the same mutation; nothing
is paired by position, and whatever does not pair counts as only in Infection or only in php-strain.
The tools print diffs differently: Infection diffs its reprint of the whole file and shows context
lines, php-strain diffs the original source of the mutated node against the printed mutated node (so
a multi-line node comes out reformatted). Pairing therefore goes in three steps, and the comparison
prints how many pairs each step made:

1. **equal diff** – the removed and added lines are equal, each with whitespace collapsed (context
   lines and `---`/`+++` headers do not count);
2. **the same change of tokens** – each diff is read as PHP tokens without whitespace, comments and
   trailing commas, as the code before (context and removed lines) and after (context and added lines)
   the mutation; the tokens both start and end with are cut off, and what is left is the change, e.g.
   `` → `!` for an `if` negation however much of the statement the diff shows. The cut-off tokens of the
   code before are the change's context: two changes match when they are equal and, of the two contexts,
   the shorter is where the longer meets the change (commas aside, as a hunk can end at a list's
   trailing comma). This keeps apart changes that look alike, like the two `&&` of `a && b && c`.
   Hunks that change no token (blank lines dropped by Infection's reprint) are left out, and a pure
   removal or insertion next to equal code (`f(1); f(2); f(3);`) is tried at every place it can be read;
3. **the same change of tokens without parentheses, literals by value** – as step 2, but without `(`
   and `)`, without the braces of `{$a->b}` in a string, and with number and constant string literals written by their value, as a printer drops
   redundant parentheses and writes `1_000_000` as `1000000` and `"\0"` as `"\x00"`.

In steps 2 and 3 two mutants pair only when each is the other's only match among the mutants of the
site still unpaired.

Limit of steps 2 and 3: contexts are compared only as far as the shorter one reaches (php-strain's
diff often shows just the mutated node). Uniqueness rules out ambiguity, not a wrong identity: where
the tools' generation diverged at a site, so that each produced a different single mutant making the
same change of tokens (the same `&&` → `||` on different operators of one line, say), the two pair as
one common mutant. Step 1 does not have this limit, and the comparison prints how many pairs each
step made.

Each report lists killed, escaped, timed out, errored and uncovered mutants, but neither lists the
mutants it skipped. php-strain's manifest (`<tmp-dir>/cache/manifest.json`, copied next to the reports
by `run.sh`) says which mutants php-strain generated but could not express as a runtime switch
(`unsupported`); with it the comparison separates Infection's mutants that php-strain skipped from
those it did not generate at all.

The comparison prints the mutants only in Infection, only in php-strain, the common ones, the state
agreement on the common ones (exact states: `killed`, `escaped`, `timeout`, `error`, `uncovered`) and
every difference as `file:line mutator infection→strain` (`none` for a missing side).
