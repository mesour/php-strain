# PHPUnit 10.5–13 Support and Release Preparation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** php-strain behaves the same on target projects using PHPUnit 10.5, 11.5, 12 or 13, installs with `composer require --dev mesour/php-strain`, and has a user README, a changelog and CI.

**Architecture:** The adapter always runs against the target project's PHPUnit. One `PhpUnitAdapter` stays; what differs between majors (boot, building and sorting the suite) moves behind a small internal seam chosen at boot by `PHPUnit\Runner\Version`; small differences use `class_exists`/`method_exists`. The tool's own suite stays on PHPUnit 11.5; adapter tests already run every scenario in a subprocess that loads the fixture project's `vendor/`, which becomes selectable per PHPUnit major.

**Tech Stack:** PHP ≥ 8.3, PHPUnit 10.5 / 11.5 / 12 / 13 (target side), Docker (`./dev`), Composer, GitHub Actions.

**Spec:** `docs/superpowers/specs/2026-12-24-podpora-phpunit-10-13-design.md`. Evidence: `docs/research/2026-12-24-phpunit-10-13-survey.md` (item × version table in §2a, per-version findings in §4). `docs/research/phpunit-survey-prototype/PhpUnitAdapter.php.txt` is a throwaway prototype: read it for the shape of a change, take nothing from it without a test.

## Global Constraints

- Work on `main`, one commit per step that says "Commit", English commit messages, no push (the controller pushes).
- No PHP on the host. Everything through Docker from the repository root: `./dev vendor/bin/phpunit`, `./dev php …`, `./dev composer …`.
- The whole suite (`./dev vendor/bin/phpunit`) passes with no output after the summary at the end of every task; run it twice at the end of a task that touches `src/Runtime` (fork tests can be order-sensitive).
- Same behaviour on every supported major: same mutant states, same refusals, same exit codes (0 ok, 1 score below minimum, 2 baseline or tool failure, 3 environment or unsupported suite).
- Nothing PHPUnit honours may be silently ignored in a way that yields a wrong mutant state: honour it, refuse it with `UnsupportedSuite` (exit 3), or list it in the README as unsupported when the failure is loud (exit 2).
- `bin/strain-worker` loads only `src/Runtime` and the target project's autoloader; never the tool's own autoloader.
- Supported target versions are the latest minor of each major: 10.5, 11.5, 12.x, 13.x. PHP floor stays `>=8.3`; PHPUnit 13 needs PHP ≥ 8.4.1.
- No change to scheduling, time limits, re-runs, the compiler, or report formats.
- Messages printed by the tool are English. README and CHANGELOG are English. Documents under `docs/benchmarks` and `docs/superpowers` are Czech.
- Never read, run or modify anything under `~/maya-projects/klivo-cms`. Send nothing about this project to external services beyond downloading public packages.
- A test that makes no sense on a major (the feature does not exist there) is skipped with a reason naming the major; it must not pass vacuously.

## Review Focus

- A project on PHPUnit 9 or 14: clean exit 3 naming the version found and the supported ones, in both `record` and `mutate`, before anything else of PHPUnit is touched. (Task 1)
- A `#[IgnoreDeprecations]` test under `failOnDeprecation`: baseline passes and no mutant is killed by the ignored deprecation, on 11.5, 12, 13; on 10.5 the equivalent settings (`restrictDeprecations`, suppression) behave as PHPUnit 10.5 does. (Tasks 1, 4)
- A PHPUnit 13 project whose bootstrap installs its own error handler (as Symfony and Laravel do): same outcomes as on 11.5, and warnings raised by mutated code still reach the verdict. (Task 5)
- `#[Repeat]`/`#[Retry]` anywhere in a PHPUnit 13 suite: exit 3 naming the test, never a wrong state. (Task 5)
- The tool installed inside the target's `vendor/` while the target itself requires another `nikic/php-parser` minor or has no Infection: `vendor/bin/strain` runs; an unsatisfiable requirement fails in Composer, not at run time. (Task 6)

---

### Task 1: Fixes for today's PHPUnit 11.5 and the version gate

**Files:**
- Modify: `src/Runtime/PhpUnitAdapter.php` (`boot()`, issue filter import), `src/Runtime/UnsupportedSuite.php` only if a second message shape is needed, `composer.json`, `composer.lock`
- Create: `tests/fixtures/project/tests-issue-filter/IssueFilterTest.php`, `tests/fixtures/project/phpunit.issue-filter.xml`, `tests/fixtures/project/phpunit.baseline.xml` with its baseline file and `tests-baseline/BaselineTest.php`
- Test: `tests/Runtime/PhpUnitAdapterTest.php`, `tests/Runtime/ForkRunnerTest.php` (one worker-level test per item)

**Interfaces:**
- Produces: `PhpUnitAdapter::SUPPORTED_MAJORS` (`list<int>`, `[11]` after this task; later tasks extend it), checked first thing in `boot()`; an unsupported major throws `UnsupportedSuite` whose message contains `PHPUnit <full version>` and the supported majors.

- [ ] **Step 1: Failing test for the issue filter.** Fixture `phpunit.issue-filter.xml` with `failOnDeprecation="true"`, `failOnWarning="true"`, a `<source restrictWarnings="true">` including only `src`, and two tests: `testIgnoredDeprecation` with `#[IgnoreDeprecations]` triggering `E_USER_DEPRECATED`, and `testOutsideSourceWarning` triggering `E_USER_WARNING` from a file outside `<source>`. Adapter test `testIssuesPhpunitIgnoresDoNotFailATest`: both outcomes are `pass` (today: `warned`). Run it, see it fail.
- [ ] **Step 2: Fix.** The filter class is `PHPUnit\TestRunner\IssueFilter`. Keep the `class_exists` guard (10.5 has none). Run the test, see it pass; run all adapter tests.
- [ ] **Step 3: Failing test for the version gate.** A scenario whose autoloader defines a fake `PHPUnit\Runner\Version` (`id()` → `9.6.0`, `series()`, `majorVersionNumber()` → 9) before the adapter loads: `boot()` throws `UnsupportedSuite`, message contains `PHPUnit 9.6.0` and `11`. Worker-level test: `record` and `mutate` exit 3 with that message on stderr and write no `recording.json` / `results.json`.
- [ ] **Step 4: Implement the gate** at the top of `boot()`, before `Builder` is touched. `UnsupportedSuite` thrown from `boot()` must reach exit 3 in both worker modes (check `record`'s catch).
- [ ] **Step 5: Baseline probe.** Fixture with `<source baseline="baseline.xml">` listing one deprecation triggered by a test, under `failOnDeprecation="true"`. First establish by running PHPUnit itself in the fixture that it reports OK. Then an adapter test `testIssuesInTheBaselineDoNotFailATest` expecting `pass`. If it fails today (the survey expects so): load the baseline the way `PHPUnit\TextUI\Application` does on 11.5 if that is a few lines through existing PHPUnit classes; otherwise make `build()` refuse a configured baseline with `UnsupportedSuite` (`a baseline of issues (<source baseline="…">)`) and change the test to expect the refusal. Apply the same choice to deprecation triggers (`<deprecationTrigger>`): probe, then honour or refuse. Record in the report which was chosen and why.
- [ ] **Step 6: Lock file on PHP 8.3.** Add `"platform": {"php": "8.3.0"}` under `config` in `composer.json`, run `./dev composer update --lock` (or a full `update` if packages must go down), confirm `./dev composer check-platform-reqs` and that no locked package requires PHP above 8.3. Full suite.
- [ ] **Step 7: Commit** (three commits: filter; gate; baseline; lock — one each).

### Task 2: Running the adapter tests against a chosen PHPUnit major

**Files:**
- Create: `tests/fixtures/phpunit-10/composer.json`, `-11/`, `-12/`, `-13/` (each requires only `phpunit/phpunit` at `^10.5`, `^11.5`, `^12.5`, `^13.5`; `composer.lock` committed; `vendor/` git-ignored), `tests/bootstrap.php`, `bin/test-matrix`
- Modify: `phpunit.xml` (`bootstrap="tests/bootstrap.php"`), `.gitignore`, `docker/Dockerfile` (`ARG PHP_VERSION=8.4`), `dev` (environment variable `STRAIN_PHP`, default `8.4`, image `strain-dev` for 8.4 and `strain-dev-<version>` otherwise), every test helper that names the fixture's or the tool's `vendor/autoload.php` for a PHPUnit-loading subprocess (`PhpUnitAdapterTest::scenario`, `RecordRunTest`, `ForkRunnerTest`, `RunCommandTest`)
- Remove from git: the symlink `tests/fixtures/project/vendor` (created by the bootstrap)

**Interfaces:**
- Produces: environment variable `STRAIN_FIXTURE_PHPUNIT` (`10`|`11`|`12`|`13`; unset = the tool's own vendor, as today). `tests/bootstrap.php` loads the tool's autoloader and points `tests/fixtures/project/vendor` at `tests/fixtures/phpunit-<N>/vendor` (or `../../../vendor` when unset); if the chosen vendor is not installed it fails with a message giving the command to install it.
- Produces: `Strain\Tests\Support\FixturePhpunit::major(): int` (the major the fixture runs, read from the fixture vendor's installed version) and `::requireMajor(TestCase $test, int ...$majors): void` (skips with `needs PHPUnit <list>, fixture has <N>`).
- Produces: `bin/test-matrix [majors…]` — for each major (default: every one the running PHP allows) installs the fixture vendor if missing, runs `vendor/bin/phpunit tests/Runtime tests/Cli` with `STRAIN_FIXTURE_PHPUNIT` set, prints one line per major (`PHPUnit 12: OK (N tests…)` / `FAILED`), restores the default symlink, exits non-zero if any failed. Run as `./dev bin/test-matrix` and `STRAIN_PHP=8.3 ./dev bin/test-matrix`.

- [ ] **Step 1:** Add the four fixture directories and lock files; `.gitignore` their `vendor/` and the project symlink.
- [ ] **Step 2:** `tests/bootstrap.php` and `FixturePhpunit`, with a unit test of `major()` on the default vendor (11).
- [ ] **Step 3:** Go through the test helpers: a temporary project that symlinks or generates `vendor` must follow the chosen fixture vendor, while the tool itself (`bin/strain`, compiler) keeps using the tool's vendor. Default run: whole suite passes unchanged.
- [ ] **Step 4:** `Dockerfile` argument and `dev` variable; `STRAIN_PHP=8.3 ./dev php -v` prints 8.3; `STRAIN_PHP=8.3 ./dev composer install --dry-run` reports no platform problem.
- [ ] **Step 5:** `bin/test-matrix`. Expected now: `PHPUnit 11: OK`; 10, 12, 13 fail at the version gate — the script reports them as failed and exits non-zero. Record the first failing message per major in the report.
- [ ] **Step 6:** `README.md` Development section: the two commands. Commit.

### Task 3: PHPUnit 12

**Files:**
- Modify: `src/Runtime/PhpUnitAdapter.php`
- Create: fixtures under `tests/fixtures/project/` for PHPUnit notices, `#[IgnorePhpunitWarnings]`, a per-testsuite bootstrap
- Test: `tests/Runtime/PhpUnitAdapterTest.php`

**Interfaces:**
- Consumes: `SUPPORTED_MAJORS`, `FixturePhpunit::requireMajor`.
- Produces: `SUPPORTED_MAJORS = [11, 12]`.

- [ ] **Step 1:** Add 12 to `SUPPORTED_MAJORS`; `./dev bin/test-matrix 12`. Fix what fails; the survey predicts nothing beyond the PHPT message (the class moved to `PHPUnit\Runner\Phpt\TestCase`; the refusal message must still name the `.phpt` file).
- [ ] **Step 2: PHPUnit notices.** Failing test first (`requireMajor(12, 13)`): with `failOnPhpunitNotice="true"` a test that triggers a PHPUnit notice ends `warned`; without the setting it ends `pass`. Implement: subscribe to `PHPUnit\Event\Test\PhpunitNoticeTriggered` only when the interface exists (the subscriber class must not be declared on 10/11 — declaring a class implementing a missing interface is fatal), issue kind `phpunitNotice`, `failingIssues()` reads `failOnPhpunitNotice`/`doNotFailOnPhpunitNotice` only when the configuration has them.
- [ ] **Step 3: `#[IgnorePhpunitWarnings]`.** Failing test first: such a test triggering a PHPUnit warning under `failOnPhpunitWarning="true"` ends `pass`. Implement with `method_exists($event, 'ignoredByTest')`.
- [ ] **Step 4: Per-testsuite bootstrap.** Failing test first: a configuration with `<testsuite name="a" bootstrap="suite-bootstrap.php">` whose test passes only if that script ran. Implement by loading the scripts as PHPUnit 12's `BootstrapLoader` does (same order relative to the main bootstrap; read `vendor/phpunit/phpunit/src/TextUI/…` in the phpunit-12 fixture vendor), or refuse with `UnsupportedSuite` if it cannot be done without `Application`; test the choice made.
- [ ] **Step 5:** `./dev bin/test-matrix 11 12` both OK; full default suite twice. Commit.

### Task 4: PHPUnit 10.5

**Files:**
- Modify: `src/Runtime/PhpUnitAdapter.php`
- Test: `tests/Runtime/PhpUnitAdapterTest.php`

**Interfaces:**
- Produces: `SUPPORTED_MAJORS = [10, 11, 12]`; the gate additionally refuses a 10.x below 10.5 and an 11.x below 11.5 (message names the minimum).

- [ ] **Step 1:** Add 10; `./dev bin/test-matrix 10`. Guard `PHPUnit\Runner\DeprecationCollector\Facade::init()` with `class_exists`.
- [ ] **Step 2: Issue filtering without `IssueFilter`.** On 10.5 the adapter's fallback checks only `wasSuppressed()`. Read `src/Runner/TestResult/Collector.php` in the phpunit-10 fixture vendor and make the fallback apply the same conditions the collector applies before counting an issue (`ignoredByTest`, `ignoredByBaseline`, `ignoreSuppressionOf*`, `restrictDeprecations/Notices/Warnings` with the source filter). Tests first, each compared with what PHPUnit 10.5 itself reports for the same fixture (run PHPUnit in the fixture once and state its result in the test's comment): the Task 1 issue-filter fixture (adapted where an attribute does not exist on 10.5), a suppressed (`@`) warning with and without `ignoreSuppressionOfWarnings`.
- [ ] **Step 3:** Minimum-minor check with a fake-`Version` scenario test (10.4.2 → exit 3).
- [ ] **Step 4:** `./dev bin/test-matrix 10 11 12` OK; `STRAIN_PHP=8.3 ./dev bin/test-matrix` OK for 10, 11, 12. Full default suite twice. Commit.

### Task 5: PHPUnit 13

**Files:**
- Create: `src/Runtime/SuiteFactory.php` (interface), `src/Runtime/SuiteFactory10.php` (10–12), `src/Runtime/SuiteFactory13.php`; register them in `src/Runtime/autoload.php` so that only the one in use is loaded
- Modify: `src/Runtime/PhpUnitAdapter.php`, `src/Runtime/SourceInterceptor.php` only if the error-handler fixture shows a difference
- Create: fixtures for `#[Repeat]`, `#[Retry]`, a bootstrap that installs its own error handler
- Test: `tests/Runtime/PhpUnitAdapterTest.php`, `tests/Runtime/ForkRunnerTest.php`

**Interfaces:**
- Produces: `interface SuiteFactory { public function applyPhpSettings(Configuration $c): void; public function build(Configuration $c): TestSuite; }` — `build()` returns the suite built, sorted and filtered exactly as `PhpUnitAdapter::build()` does today on 11.5. A file naming classes that do not exist on the running major must never be loaded on it.
- Produces: `SUPPORTED_MAJORS = [10, 11, 12, 13]`.

- [ ] **Step 1: Extract the seam with no behaviour change.** Move the PHP-settings handling and the build/sort/filter part into `SuiteFactory10`; default suite and `bin/test-matrix 10 11 12` still OK. Commit.
- [ ] **Step 2: `SuiteFactory13`.** `PhpHandler`, `TestSuiteBuilder`, `TestSuiteFilterProcessor` take the event `Emitter`; ordering through `Runner\ExecutionOrder\ReorderPipeline::fromConfiguration(…)` and `TestSuiteSorter::apply()` with `NullTestRunHistory`; `isRunClassInSeparateProcess` guarded. Add 13; `./dev bin/test-matrix 13` and fix what fails. Random order with a fixed seed must give the same test order as PHPUnit 13 itself (test comparing with `phpunit --list-tests`-independent evidence: the order of `PreparationStarted` ids under `executionOrder="random"` and a seed equals the order PHPUnit prints with `--testdox` for the same fixture — state PHPUnit's order in the test).
- [ ] **Step 3: `#[Repeat]`/`#[Retry]`.** Failing test first (`requireMajor(13)`): a suite containing either attribute is refused by `build()` with `UnsupportedSuite` naming the attribute and the test. Detect through the suite tree (`IterativeTestSuite` children) or metadata.
- [ ] **Step 4: Error-handler chaining.** Fixture whose bootstrap installs an error handler that converts warnings to exceptions for one marker and forwards the rest, with tests and a mutant whose mutated code raises a warning. Assert on every major the same outcomes (`./dev bin/test-matrix`), including the mutant's state through the worker with the source interceptor active. If 13 differs, fix in the adapter or interceptor and correct the comment at `SourceInterceptor.php` about PHPUnit's handler.
- [ ] **Step 5: Run limit and deprecation filters.** `<phpunit timeout="…">`: ignored; one test that a configuration with it runs as without. Deprecation filters / issue trigger resolvers configured only by `Application`: probe with a fixture; honour if a few lines through PHPUnit's own classes, otherwise leave unsupported and make sure the failure is loud (baseline failure, exit 2) — record the choice for the README.
- [ ] **Step 6:** `./dev bin/test-matrix` (all four) OK; `STRAIN_PHP=8.3 ./dev bin/test-matrix` OK for 10–12 and reports 13 as not runnable on this PHP (not as failed). Full default suite twice. Commit.

### Task 6: Installation through Composer

**Files:**
- Modify: `composer.json` (`"name": "mesour/php-strain"`, `"type": "library"`, `"bin": ["bin/strain"]`, `keywords`, `homepage`/`support` pointing at the GitHub repository), `bin/strain`, `bin/strain-compile`, `bin/strain-worker`, `src/Cli/RunCommand.php` where it locates the other entry scripts
- Create: `tests/Cli/InstalledPackageTest.php`

**Interfaces:**
- Produces: entry scripts that find the autoloader in both layouts: `<package>/vendor/autoload.php` (own checkout) and `<project>/vendor/autoload.php` (installed at `<project>/vendor/mesour/php-strain`); Composer's `$_composer_autoload_path` is used when set. The worker still loads only `src/Runtime` plus the target project's autoloader.

- [ ] **Step 1: Failing test.** `InstalledPackageTest::testRunsFromAProjectsVendorBin`: in a temporary directory create a project (`composer.json` requiring `mesour/php-strain` as `@dev` from a `path` repository pointing at the checkout with `"options": {"symlink": false}`, and `phpunit/phpunit ^11.5`), one class with one arithmetic method, one test, `phpunit.xml`, `infection.json5`; run `composer install` (skip with a reason if there is no network — detect by Composer's failure output, not silently), then `vendor/bin/strain --threads=2 --no-progress`; assert exit 0 and that the report counts at least one killed mutant. Mark it `#[Group('install')]`; it is part of the default suite.
- [ ] **Step 2:** Make it pass. Run it also with the project on PHPUnit 12.
- [ ] **Step 3:** `./dev composer validate --strict` passes. Full suite. Commit.

### Task 7: User README and changelog

**Files:**
- Modify: `README.md`
- Create: `CHANGELOG.md`

- [ ] **Step 1:** Rewrite `README.md` in this order: what it is and how it differs from Infection (same mutators and configuration file; one warm process forked per mutant); status (0.x, early); requirements (PHP ≥ 8.3 with `pcntl`, Linux or macOS, PHPUnit 10.5 / 11.5 / 12 / 13 as a table with the PHP each needs); installation; first run; configuration (`infection.json5` keys that are read, those ignored); every command-line option (read `bin/strain` and `src/Cli/RunCommand.php`; document only what exists); exit codes; reading the output and the seven mutant states; performance (only numbers present in `docs/benchmarks/2026-12-klivo-cms.md`, stated as measured on one private project, with the link; no claim about other projects); what is refused or unsupported per PHPUnit major (from Tasks 1–5 reports); known limitations (keep the existing items, add the dependency conflict with a project's own `infection/infection` other than 0.35.16); development (`./dev`, `bin/test-matrix`); licences.
- [ ] **Step 2:** Every command shown in the README is run once in the fixture or the install-test project and its output matches what the README says. List them in the report.
- [ ] **Step 3:** `CHANGELOG.md` (Keep a Changelog layout) with `## [Unreleased]` summarising what exists for the first release. Commit.

### Task 8: CI on GitHub

**Files:**
- Create: `.github/workflows/tests.yml`

- [ ] **Step 1:** Workflow on `push` and `pull_request`, `permissions: contents: read`, no secrets. Job `suite`: PHP 8.3 and 8.4 (`shivammathur/setup-php` pinned to a commit SHA, extensions `pcntl`, `posix`), `composer install`, `vendor/bin/phpunit`. Job `matrix`: PHP 8.3 × {10, 11, 12}, PHP 8.4 × {10, 11, 12, 13}, `bin/test-matrix <major>`. Actions pinned by SHA with the version in a comment; Composer cache keyed by the lock files.
- [ ] **Step 2:** Validate the YAML locally (parse it) and check that every command in it is one that ran green locally in Tasks 2–6. Add the status badge to the README. Commit. (The first real run happens when the controller pushes.)
