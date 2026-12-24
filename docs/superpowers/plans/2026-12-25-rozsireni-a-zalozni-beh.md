# PHPUnit Extensions and the Fallback Run Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** php-strain runs every PHPUnit 10.5–13.5 suite that Infection runs: suites with PHPUnit extensions run in the shared process, and tests the shared process cannot run are run for their mutants in a new process through PHPUnit's own command line ("fallback run").

**Architecture:** The shared process stays the default. A fallback run is one more kind of child of `ForkRunner`: the forked child becomes a session leader and `exec`s `php <project>/vendor/bin/phpunit --filter …` over the compiled code; a prepend file, injected through an extra ini directory in `PHP_INI_SCAN_DIR`, switches on the compiled sources and the mutant in that process and in the processes PHPUnit starts for isolated tests. Fallback tests are recorded the same way (one process per test) and merged into the one `recording.json`; a mutant's shared tests run first and its fallback tests only when the result is `escaped`.

**Tech Stack:** PHP ≥ 8.3, `pcntl`, `posix`; PHPUnit 10.5 / 11.5 / 12 / 13.5 of the target project; existing `src/Runtime` (no new dependencies).

**Spec:** `docs/superpowers/specs/2026-12-25-rozsireni-a-zalozni-beh-design.md` (approved 2026-12-25; default fallback recording granularity: per test, per class as an option).

## Global Constraints

- A mutant's state is the same whether its tests ran in the shared process or in a fallback run. Silent wrong states are the one thing that must not happen: anything the tool cannot decide ends with exit 2 or 3 and a message.
- Same behaviour on every supported major (10.5, 11.5, 12, 13.5): same mutant states, same exit codes (0 ok, 1 score below minimum, 2 baseline or tool failure, 3 environment or invalid/unsupported configuration). Every new test runs in `bin/test-matrix` on all four majors unless a `FixturePhpunit::requireMajor()` call states why not.
- The suite passes under both ini set-ups (`./dev vendor/bin/phpunit` and `STRAIN_INI=production ./dev vendor/bin/phpunit`), with nothing printed after the summary, at the end of every task.
- `recording.json` keeps its shape (`tests`, `classes`, `outsidePoints`, optional `randomSeed`); additions are optional keys. `results.json` and the report formats do not change.
- `bin/strain-worker` and the prepend file load only `src/Runtime` and the target project's autoloader; never the tool's own autoloader.
- No test moves to the fallback run without being counted and named with its reason in the output (spec §2 "Čemu se vyhnout").
- What stays refused with exit 3: unsupported PHPUnit version, missing `pcntl`/`posix`, invalid configuration, a missing `vendor/autoload.php`.
- No change to the time-limit rule (`min(cap, 5 × recorded + 1 s)`), to the re-run rule for timed-out mutants, to the compiler, or to the mutators.
- The mutation phase keeps descriptors 0–2 on `/dev/null` and reports over its report descriptor; fallback processes inherit that.
- Messages printed by the tool are English. README and CHANGELOG are updated in the task that changes behaviour a user can see.
- Work on `main`, focused commits, no push by implementers, no tags.

## Review Focus

1. A `--filter` that matches no test makes PHPUnit exit 0 ("No tests executed"), which would read as `escaped`. Expected: a fallback run whose selected tests did not all run is a tool error (exit 2), never a state. Owned by Task 2 (test: a job with a filter for a non-existent method).
2. A mutant that breaks the project's bootstrap or autoloaded files in a fallback process (fatal error before any test). Expected: `killed`, as in the shared process, not a tool error; a broken prepend file or work directory is a tool error. Owned by Task 2.
3. A fallback process that outlives its limit and has started processes of its own (PHPUnit's isolated-test children, a server the test started). Expected: the whole session is killed and reaped, the state is `timeout`, nothing is left running. Owned by Task 4.
4. Data-provider tests and tests whose names contain regex metacharacters or `with data set "…"` text. Expected: the filter selects exactly the recorded tests on all four majors. Owned by Task 3.
5. A project whose own `php.ini`/`PHP_INI_SCAN_DIR` or `auto_prepend_file` is already set. Expected: the project's scan directories and its own prepend file still take effect in fallback processes (the tool's ini directory is added, the project's prepend file is chained), or the run stops with exit 3 naming the conflict. Owned by Task 2.

## File Structure

- `src/Runtime/fallback-prepend.php` — the prepend file (new). Reads the job from the environment, enables `SourceInterceptor`, sets `M::$id`, writes the "started" marker, and in record mode writes the hits at shutdown.
- `src/Runtime/FallbackJob.php` — value object + (de)serialisation of one fallback job (new).
- `src/Runtime/FallbackCommand.php` — builds the PHPUnit command line, the filter and the environment for a job (new).
- `src/Runtime/FallbackResult.php` — reads what a finished fallback process left (marker, JUnit log, hit files) and turns exit status + files into an outcome (new).
- `src/Runtime/FallbackRecord.php` — records the fallback tests and merges them into the recording (new).
- `src/Runtime/FallbackTests.php` — decides which tests are fallback tests and why (new).
- `src/Runtime/PhpUnitAdapter.php`, `SuiteFactory*.php` — extensions, run events, classification instead of refusal (modify).
- `src/Runtime/MutationPlan.php`, `ForkRunner.php`, `WarmUpPlan.php` — fallback classes per mutant, exec children, reassignment (modify).
- `bin/strain-worker`, `src/Cli/RunCommand.php` — options, output lines, reasons file (modify).
- `tests/fixtures/project/…` — one fixture configuration per reason (new), `tests/Runtime/Fallback*Test.php`, `tests/Cli/FallbackRunTest.php` (new).

---

### Task 1: PHPUnit extensions in the shared process

**Files:**
- Modify: `src/Runtime/PhpUnitAdapter.php`, `src/Runtime/SuiteFactory.php`, `SuiteFactory10.php`, `SuiteFactory13.php`, `src/Runtime/RecordRun.php`, `bin/strain-worker`
- Create: `tests/fixtures/project/phpunit.extension-*.xml`, `tests/fixtures/project/src-extension/…`, `tests/fixtures/project/tests-extension/…`
- Test: `tests/Runtime/PhpUnitAdapterTest.php`, `tests/Runtime/ForkRunnerTest.php`

**Interfaces:**
- Produces: `PhpUnitAdapter::boot()` no longer lists registered extensions as an unsupported feature. `PhpUnitAdapter::finish(): void` — emits the end-of-run events (`ExecutionFinished`, `TestRunner\Finished`) once; called by the record run after all classes and by the mutate parent at its end, never in forked children. `PhpUnitAdapter::wholeSuiteFallbackReasons(): list<string>` — reasons why the shared process cannot be used at all (empty = usable): an extension that requires code coverage collection, an extension PHAR directory that cannot be loaded; Task 5 consumes it (until then a non-empty list is still `UnsupportedSuite`, exit 3).

- [ ] **Step 1: Write the failing tests.** Fixture extension `Fixture\Extension\StartedGate` (implements `PHPUnit\Runner\Extension\Extension`, subscribes to `TestRunner\Started`, `TestRunner\ExecutionStarted`, `TestSuite\Started`, `Test\PreparationStarted`, `TestRunner\ExecutionFinished`, `TestRunner\Finished`; appends each event's short name to a log file named by its `parameter`; sets a static flag on `TestRunner\Started`). Fixture test `GateTest` passes only when the flag is set. Assertions: (a) the adapter scenario `phpunit.extension-gate.xml` records with every test passing; (b) the log's event order equals the order PHPUnit's own run writes for the same configuration, up to `ExecutionStarted` and for the end events (run real PHPUnit of the fixture major in the test and compare); (c) through `ForkRunner`: one killed and one escaped mutant with the extension active, warm and `--no-warm`, and the end events appear once in record and once in the mutate parent, never per child; (d) extension parameters reach `bootstrap()`; (e) an extension calling `$facade->requireCodeCoverageCollection()` → exit 3 with the reason text from `wholeSuiteFallbackReasons()`; (f) an extension calling `replaceOutput()`/`replaceProgressOutput()`/`replaceResultOutput()` runs and prints nothing.
- [ ] **Step 2: Run them, expect exit 3 "extensions" refusals / missing-event failures.**
- [ ] **Step 3: Bootstrap extensions as `PHPUnit\TextUI\Application` of the running major does** (`ExtensionBootstrapper` + `ExtensionFacade`, before the event facade is sealed; on 13 in the position `Application::run()` has it relative to the steps the adapter already mirrors). Extension PHARs from `extensionsDirectory`: load as PHPUnit does if that is a few lines on the major, otherwise add a whole-suite reason.
- [ ] **Step 4: Emit the run events** in PHPUnit's order: start events once per process that builds a suite (record run; mutate parent before the warm-up; a `--no-warm` child before its first class), end events through `finish()`. Check in each major's `TestRunner::run()` which events it emits between `Configured` and the first test and mirror exactly those.
- [ ] **Step 5: Run the tests on all four majors (`./dev php bin/test-matrix`), both inis; commit.**
- [ ] **Step 6: README/CHANGELOG:** extensions are no longer refused; what is ignored (output replacement), what sends the suite to exit 3 for now (coverage-requiring extensions; lifted in Task 5).

### Task 2: One fallback run — the prepend file, the command, the result

**Files:**
- Create: `src/Runtime/fallback-prepend.php`, `src/Runtime/FallbackJob.php`, `src/Runtime/FallbackCommand.php`, `src/Runtime/FallbackResult.php`, `tests/Runtime/FallbackRunTest.php`, fixtures `phpunit.isolation-method.xml`, `phpunit.isolation-class.xml`, `phpunit.isolation-suite.xml` with `tests-isolation/…`
- Modify: `src/Runtime/autoload.php`

**Interfaces:**
- Produces:
  - `final class FallbackJob { public function __construct(public readonly string $mode /* 'record'|'mutate' */, public readonly int $mutant /* 0 = none */, public readonly string $mapFile /* compiled-source map the worker already uses */, public readonly string $outDir /* empty, per run */, public readonly string $projectDir, public readonly string $phpunitXml, public readonly array $tests /* class => list<test id>|null (null = whole class) */) }` with `toFile(string $path): void` and `static fromFile(string $path): self`.
  - `FallbackCommand::for(FallbackJob $job, string $jobFile, string $iniDir, PhpUnitAdapter|int $major): array{argv: list<string>, env: array<string, string>}` — `argv` = `[PHP_BINARY, <-d settings of the running worker that are not in any ini file: see step 3>, <project>/vendor/bin/phpunit, '--configuration', xml, '--filter', regex, '--log-junit', "$outDir/junit.xml", …]`; `env` = the current environment plus `STRAIN_FALLBACK_JOB=<jobFile>` and `PHP_INI_SCAN_DIR=<existing value or empty>:<iniDir>` (a leading empty element keeps PHP's compiled-in scan directory).
  - `FallbackCommand::prepareIniDir(string $workDir): string` — writes `<workDir>/fallback-ini/strain.ini` with `auto_prepend_file=<abs path of fallback-prepend.php>`; when the running PHP already has an `auto_prepend_file`, the job records it and the prepend file `require`s it after its own work.
  - `FallbackResult::read(FallbackJob $job, int $waitStatus): array{outcome: 'passed'|'failed'|'tool-error', message: string, tests: array<string, float> /* test id => seconds, from the JUnit log */, hits: list<int> /* record mode: union of all hit files */}`.
  - Environment variable `STRAIN_FALLBACK_JOB`; marker file `<outDir>/started.<pid>.<random>` written by every PHP process that ran the prepend file; hit files `<outDir>/hits.<pid>.<random>.json` (record mode).
- Consumes: `SourceInterceptor::enable(array $map)`, `M::$id`, `M::take()`.

- [ ] **Step 1: Write the failing tests** (each starts the command with `proc_open` directly; no scheduling yet), on fixtures with one source class and tests using `#[RunInSeparateProcess]`, `#[RunTestsInSeparateProcesses]`, and `processIsolation="true"`:
  - no mutant → `passed`; `tests` lists exactly the selected test ids; at least two `started.*` markers for an isolated test (PHPUnit's process and its child);
  - a mutant the isolated test kills → `failed`; a mutant it does not kill → `passed` (proves the mutant is active inside PHPUnit's child process);
  - record mode → `hits` contains the mutant ids of the lines the isolated test executes, and none for a class it does not touch;
  - Review Focus 1: a job whose filter names a method that does not exist → `tool-error` ("selected tests did not run": expected ids vs. the JUnit log);
  - Review Focus 2: a mutant that makes a file loaded by the bootstrap throw → `failed`; a job with an unreadable `mapFile` → `tool-error`; PHPUnit exiting non-zero with no `started.*` marker → `tool-error`;
  - Review Focus 5: with `PHP_INI_SCAN_DIR` already set to a directory holding `memory_limit=77M`, the fallback process sees 77M; with an existing `auto_prepend_file`, both prepend files ran (the project's one writes a marker);
  - `-d` settings: a worker started with `-d memory_limit=99M` gives fallback processes 99M (see step 3).
- [ ] **Step 2: Run, expect failures (classes missing).**
- [ ] **Step 3: Implement.** The prepend file does nothing when `STRAIN_FALLBACK_JOB` is unset (it must be harmless in any PHP process that inherits the ini directory). It loads `src/Runtime/autoload.php` by path, never Composer's. `-d` settings: PHP gives no list of command-line `-d` values; compare `ini_get_all(null, false)` against `php_ini_loaded_file()`/scanned files is not reliable — instead pass on exactly the settings `RunCommand` itself adds when it starts workers (today `opcache.enable_cli=0`) plus those named in a new environment variable `STRAIN_PHP_SETTINGS` that `bin/strain` fills from its own `-d` arguments if it can read them (`$_SERVER['argv']` does not contain them) — if it cannot, document that `-d` settings of `php bin/strain` do not reach fallback processes and that ini files and `PHP_INI_SCAN_DIR` do; adjust the last test bullet to what is true and say so in the report.
- [ ] **Step 4: Run the tests on all four majors, both inis; commit.**

### Task 3: Which tests are fallback tests; recording them

**Files:**
- Create: `src/Runtime/FallbackTests.php`, `src/Runtime/FallbackRecord.php`, `tests/Runtime/FallbackRecordTest.php`, fixtures for data providers and for names with regex metacharacters, a PHPT fixture
- Modify: `src/Runtime/PhpUnitAdapter.php`, `src/Runtime/RecordRun.php`, `bin/strain-worker`

**Interfaces:**
- Produces:
  - `PhpUnitAdapter::fallbackTests(): array<string, string>` — test id => reason, one of `'process isolation'`, `'#[Repeat]'`, `'#[Retry]'`, (others the adapter refused per test or class before this task); replaces those refusals. `PhpUnitAdapter::excludedTests(): array<string, string>` — test id (or file) => reason for tests that take no part in mutation testing at all: PHPT tests (`'PHPT: runs in a process that cannot see mutants'`).
  - The shared process never runs fallback or excluded tests: `build()` returns only shared tests; `runClass()` is not called for classes with none.
  - `FallbackTests::filter(array $tests /* class => list<test id>|null */, int $major): string` — the `--filter` regex selecting exactly these tests, data sets included.
  - `FallbackRecord::__construct(string $workDir, string $mapFile, string $projectDir, string $phpunitXml, int $major, string $granularity /* 'test'|'class' */, int $jobs)` and `run(array $fallbackTests /* id => reason */, array $classOf /* id => class */): array{tests: array<string, array{class: string, ms: float, points: list<int>, probes: list<int>, depends: list<string>, fallback: string /* the reason */}>, classes: array<string, array{overheadMs: float}>}` — throws `BaselineFailed` naming the tests that fail with no mutant.
  - `recording.json`: a test entry may carry `"fallback": "<reason>"`; a new optional top-level key `"excluded": {"<test id or file>": "<reason>"}`.
- Consumes: Task 2's `FallbackJob`, `FallbackCommand`, `FallbackResult`.

- [ ] **Step 1: Failing tests.** (a) Adapter: the three isolation fixtures, `#[Repeat]`/`#[Retry]` on 13, boot without `UnsupportedSuite` and classify exactly the affected tests with their reasons; a suite mixing shared and isolated tests keeps the shared ones in `build()`. (b) Why PHPT is excluded, as a test that documents it: PHPUnit starts PHPT processes with `-d auto_prepend_file=` (see `PhptTestCase`), so a PHPT test passes under a mutant that an equivalent PHPUnit test kills; the suite with a PHPT test boots, the PHPT test is in `excludedTests()`, a mutant only it reaches is `uncovered`. (c) `FallbackRecord` with granularity `test`: each fallback test's `points` equal the points the same test body gets in the shared record run of a twin fixture without isolation; `ms` > 0 and includes process start; a data-provider test is one entry per data set as in the shared recording (ids identical to what the shared record run would produce for that test — compare with a twin); granularity `class`: every test of the class gets the union of the class's points and the class's time split evenly. (d) Review Focus 4: test methods named with `.`/`+`/`(`-like data-set names, `with data set "a|b"`, `#0`, two classes where one name is a prefix of the other (`FooTest`, `FooTestCase`), same method name in two classes: the filter runs exactly the requested ids (checked against the JUnit log) on all four majors. (e) A fallback test that fails with no mutant → `BaselineFailed` (exit 2) naming it. (f) Worker `record`: the merged `recording.json` has shared and fallback entries, `outsidePoints` unchanged; hits a fallback process makes outside any test (bootstrap, data providers) are not attributed to the test when the same points are in the shared run's `outsidePoints`… decide and test the rule: a point reached by a fallback test's process counts for that test (the process ran only for it), except in `class` granularity where it counts for every test of the class.
- [ ] **Step 2: Run, expect failures.**
- [ ] **Step 3: Implement.** Fallback recording runs after the shared record run, `jobs` processes at a time, each in a fresh `outDir` under `<workDir>/fallback/record/`. `probes`: taken from the same hit files (the record variant writes probes into `M::$r` as negative keys). `depends`: from the adapter's dependency map as today; a fallback test that depends on another test is recorded and later run together with its dependencies in one process (the filter includes them).
- [ ] **Step 4: Matrix, both inis; commit.**

### Task 4: Deciding mutants with fallback tests

**Files:**
- Modify: `src/Runtime/MutationPlan.php`, `src/Runtime/ForkRunner.php`, `src/Runtime/WarmUpPlan.php`, `bin/strain-worker`
- Test: `tests/Runtime/MutationPlanTest.php`, `tests/Runtime/ForkRunnerTest.php`, `tests/Cli/FallbackRunTest.php`

**Interfaces:**
- Consumes: recording entries with `fallback`; Task 2 classes.
- Produces: `MutationPlan::build()` — each `toRun` entry gains `fallback: list<array{class: string, tests: list<string>}>` (possibly empty) and `fallbackTimeouts: list<float>` (one per fallback class, same rule from that class's recorded fallback time); `classes` holds only shared tests and may be empty; `timeout`/`recorded` are computed from the shared tests only. `ForkRunner::__construct(…, ?FallbackRunner $fallback = null)` where `final class FallbackRunner { public function __construct(string $workDir, string $mapFile, string $projectDir, string $phpunitXml, int $major) ; public function start(int $mutant, array $class /* {class, tests} */): array{pid: int, job: FallbackJob} /* forks; the child calls posix_setsid() and pcntl_exec()s the command */ ; public function finish(FallbackJob $job, int $waitStatus): string /* 'killed'|'escaped'|tool error thrown */ }`.

- [ ] **Step 1: Failing tests.** Plan: a mutant reached by shared and fallback tests has both lists; one reached only by fallback tests has empty `classes`; excluded tests reach nothing. Runner (fixtures from Task 2, mixed suite): (a) mutant killed by a shared test → `killed`, no fallback process started (assert by counting `fallback/mutant-<id>` directories); (b) mutant that only the isolated test kills → `killed` after the shared tests passed; (c) mutant nobody kills → `escaped` after all fallback classes ran; (d) shared `timeout` or `error` is final, no fallback run; (e) fallback-only mutant; (f) with `--threads=3` never more than 3 live children of both kinds together (trace via `STRAIN_TRACE`); (g) Review Focus 3: a fallback test that sleeps past its limit after starting a background process → `timeout`, and no process of that session is alive afterwards; (h) a fallback class times out, the re-run rule applies as for shared children (`recorded < timeout`, jobs ≥ 2, alone at the end) — the re-run repeats the fallback stage only; (i) the same mixed fixture run once normally and once with every test forced to fallback (constructor flag used by the test) gives identical states for every mutant, on all four majors; (j) states equal the states Infection 0.35.16 gives on the same fixtures: compute them once with Infection in a throwaway container that has a coverage driver, write them into the test as constants with the command used in a comment, and explain any difference that remains (known: fatal error is `killed` here, `error` there).
- [ ] **Step 2: Run, expect failures.**
- [ ] **Step 3: Implement** in `ForkRunner`: after a shared child reports `escaped` for a mutant with fallback classes, the mutant stays undecided and its fallback classes are queued, one process per class, sequentially per mutant, each taking one job slot; first `killed` decides; all passed → `escaped`. A fallback child is tracked in `$live` with a `kind`; its end is read from `pcntl_waitpid` status + `FallbackResult` instead of the verdict socket; at its deadline the parent sends `SIGKILL` to the negative pid (the session) and reaps. `STRAIN_TRACE` lines carry the kind. The no-mutant checks (`WarmUpPlan::checks`) cover shared tests only; fallback tests were checked by the fallback record.
- [ ] **Step 4: Matrix, both inis; commit.**

### Task 5: Moving tests to the fallback run instead of ending the run; whole-suite fallback

**Files:**
- Modify: `src/Runtime/ForkRunner.php`, `bin/strain-worker`, `src/Runtime/PhpUnitAdapter.php`, `src/Runtime/FallbackRecord.php`
- Test: `tests/Runtime/ForkRunnerTest.php`, `tests/Cli/FallbackRunTest.php`

**Interfaces:**
- Produces: reasons `'fails when run again in the same process'`, `'skipped when run again after the warm-up'`, `'fails its check without a mutant'`, `'shared process not usable: <whole-suite reason>'`, `'selected by --fallback'`, `'--fallback-all'`. Worker `mutate` re-plans after the checks: tests that failed a no-mutant check are recorded with `FallbackRecord` (granularity `test`), which is also their baseline in a fresh process; a test that fails there too → exit 2 as today. The updated entries are written back to `recording.json`. When `PhpUnitAdapter::wholeSuiteFallbackReasons()` is non-empty or all tests are fallback tests, the worker builds no shared suite and runs no warm-up.

- [ ] **Step 1: Failing tests.** Fixtures: a test that passes once per process and fails the second time (static counter); a test skipped on its second run; a test left out of the warm-up (slow) whose own check fails; an extension requiring coverage. Assertions: each run ends with exit 0 and the same states as the same fixture with those tests marked `#[RunInSeparateProcess]`; the output names each moved test and its reason; a test that fails in a fresh process with no mutant → exit 2; whole-suite fallback gives the same states as the shared run of a twin fixture without the blocking extension; `--no-warm` (which runs no checks) is unchanged and documented as such.
- [ ] **Step 2: Run, expect exit 2 from the current check failures.**
- [ ] **Step 3: Implement.** The checks already identify the failing tests per class; turn the abort into: collect, kill the children whose plans include those tests, record the tests through `FallbackRecord`, rebuild the plan for the affected mutants, continue. Keep one abort: a check that fails for a reason not attributable to tests (tool failure in the child) still ends with exit 2.
- [ ] **Step 4: Matrix, both inis; commit.**

### Task 6: Options, output, documentation, leftovers of the previous plan

**Files:**
- Modify: `src/Cli/RunCommand.php`, `bin/strain`, `bin/strain-worker`, `README.md`, `CHANGELOG.md`
- Test: `tests/Cli/*`

**Interfaces:**
- Produces: options `--fallback=PATTERN` (repeatable; a regex matched against `Class::method`, selecting tests to run in fallback), `--fallback-all`, `--fallback-record=test|class` (default `test`), `--show-fallback` (prints every fallback/excluded test with its reason). Output: before the mutation phase one line `Fallback run: N tests (reason: n, …); M tests excluded (PHPT: m)` when N or M > 0; with `--fallback-all` or whole-suite fallback on more than 200 tests, a hint naming `--fallback-record=class`; in the summary `Decided in the fallback run: K mutants` when K > 0. File `<work dir>/fallback.json`: `{"tests": {id: reason}, "excluded": {id: reason}, "mutants": [ids decided in the fallback run]}`.

- [ ] **Step 1: Failing CLI tests** for each option and each output line (exact text), `fallback.json`, an invalid pattern or `--fallback-record` value → exit 3; `--fallback-all` together with `--no-warm` is allowed (nothing is warmed anyway); usage line lists the options.
- [ ] **Step 2: Implement; run.**
- [ ] **Step 3: Leftovers from the previous plan's final review:** the report descriptor is a high number unlikely to collide with a test's own use (e.g. 198) rather than 3; when the mutate or record worker is ended by a signal, `bin/strain` prints `The … run was ended by signal N` (exit 2); the early-end shutdown handler no longer prevents the project's own shutdown functions from running (set the exit code without calling `exit()` first, or register the handler so that the project's functions run before it — pick what keeps "an early end is always named with exit 2" true, and test both).
- [ ] **Step 4: README** — sections "What is refused…" and "Known limitations" rewritten for the new behaviour: what runs in the fallback run and why, what it costs (one PHPUnit process per test in the recording, per class per mutant in the mutation phase), how to choose tests, PHPT exclusion and why, `-d` settings and fallback processes (as found in Task 2), what is still exit 3. Every command and output shown is run once. CHANGELOG entry.
- [ ] **Step 5: Suite + matrix, both inis; commit.**

### Task 7: Measurement

**Files:**
- Modify: `docs/benchmarks/2026-12-private-project.md` (a new dated section), `bench/README.md`
- Data: under `docs/benchmarks/data/`

- [ ] **Step 1:** On the scratchpad copy of the benchmark project (never the original; procedure in `bench/README.md`): the full unit suite with 9 jobs once, compared with the last measured totals — expectation: no test goes to the fallback run and the total does not grow beyond the spread of earlier runs (state the spread).
- [ ] **Step 2:** The Automations module with `--fallback-all`, 9 processes and 1 process, three runs each, against the Infection figures already in the document for the same module (56.16 s with 9 processes, 131.18 s with 1) — expectation from the spec: not slower than Infection; report what is measured either way, plus peak memory (`/usr/bin/time -v` or the container's cgroup peak) and CPU time of both phases.
- [ ] **Step 3:** State agreement: `--fallback-all` vs. the shared run on the same module — every mutant's state identical; list any difference with its cause.
- [ ] **Step 4:** Write the section (numbers, commands, limits of the measurement); commit.

## Self-review notes

- Spec §4.1 → Task 1; §4.2 → Task 2 (the probe of step 1 of the spec's order was run on 2026-12-25 by the controller: the prepend file reaches PHPUnit's isolated-test children on 10.5, 11.5, 12 and 13.5 and does not reach PHPT processes, because PHPUnit starts them with `-d auto_prepend_file=`); §4.3 → Tasks 3 (by suite), 5 (by behaviour, whole suite), 6 (by user); §4.4 → Task 3; §4.5 → Task 4; §4.6 → Task 6; §5 → tests in Tasks 1–5 and Task 7; §6 order kept, steps 3–5 of the spec regrouped as Tasks 2–4.
- Deviation from the spec, to be confirmed by the user: PHPT tests do not run in the fallback run; they are excluded from mutation testing with a visible count and reason, and the suite is no longer refused. The spec assumed the prepend file could reach PHPT processes; it cannot.
