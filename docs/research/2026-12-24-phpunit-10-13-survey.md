# php-strain: what supporting PHPUnit 10.5, 12 and 13 next to 11.5 would take

Survey date 2026-12-23. The repository was only read. Every download, copy and experiment was done in a temporary directory outside the repository;
the patched adapter of section 3b is kept as `docs/research/phpunit-survey-prototype/PhpUnitAdapter.php.txt`
(a throwaway prototype, not tested code).

Versions compared (installed with `composer update` in the `strain-dev` image, PHP 8.4.29):

| major | installed | `require.php` of phpunit/phpunit | directory |
|---|---|---|---|
| 10.5 | 10.5.67 | `>=8.1` | `v10/` |
| 11.5 | 11.5.58 (the version in the tool's lock file) | `>=8.2` | `v11/` |
| 12 | 12.5.50 | `>=8.3` | `v12/` |
| 13 | 13.5.5 (released 2026-12-22) | `>=8.4.1` | `v13/` |

What was run and what was only read:

- **Run:** a reflection dump of every touched class, method and constant on each version (`scripts/reflect.php`, output in `reflect-v10.txt` to `reflect-v13.txt`).
- **Run:** the unmodified adapter against each version on 14 fixture configurations (`scripts/probe.php`, `scripts/run-all.sh`, logs `probe-v11.log`, `probe-v12.log`, `probe-default.log`).
- **Run:** a version-tolerant copy of the adapter (`runtime-compat/PhpUnitAdapter.php`, about 40 changed lines) on all four versions (logs `compat-v10.log` to `compat-v13.log`).
- **Run:** the whole tool (`bin/strain`: compile, record, mutate with warm-up and forks, two threads) end to end on 24 fixture configurations per version. The original tool ran on 11 and 12 (`e2e-v11.log`, `e2e-v12.log`, `e2e2-v11.log`), and a tool copy with the tolerant adapter ran on 10.5, 11, 12 and 13 (`e2e-compat-v*.log`, `e2e2-compat-v*.log`).
- **Run:** two targeted probes: `#[Repeat]`/`#[Retry]` on 13 (`probe13-iter.log`) and the issue filter on 11.5 (`probe11-ignore.log`).
- **Read only:** behaviour changes in `Application`, `TestRunner`, `ErrorHandler`, `BootstrapLoader`, `ShutdownHandler`, `TimeLimitHandler`, the result collectors, the metadata parser and the issue events. These are marked "read" below.

---

## 1. Which PHPUnit runs at run time

- `bin/strain` loads the tool's own `vendor/autoload.php`. That vendor directory holds PHPUnit 11.5.58 as a dev dependency, but `bin/strain` never touches PHPUnit.
- `RunCommand::exec()` starts `bin/strain-worker` with `PHP_BINARY`, so the worker runs on the same PHP as the tool.
- `bin/strain-worker` deliberately does **not** load the tool's autoloader (see the comment at line 21). It loads `src/Runtime/*.php` through `src/Runtime/autoload.php`, then `require $projectDir . '/vendor/autoload.php'`.
- **So the adapter always runs against the target project's own `vendor/phpunit/phpunit`.** The tool's `require-dev phpunit/phpunit ^11.5` only drives the tool's own test suite.

What that implies:

1. Multi-version support has to live **inside the runtime code** (one adapter, or adapters picked at boot) that copes with whatever PHPUnit the project installed. Composer constraints in the tool cannot pick it.
2. The worker currently does not check the PHPUnit version. On an unsupported major it dies with a raw `Error` (exit 2: "Recording run failed: Error: Class … not found") instead of the clean exit 3 that `UnsupportedSuite` gives. A gate at boot on `PHPUnit\Runner\Version::majorVersionNumber()` is needed whatever else is done.
3. Testing is cheap to set up. The tool's own adapter tests already run every scenario in a **fresh subprocess** that loads the fixture project's `vendor/autoload.php` (`tests/Runtime/PhpUnitAdapterTest::scenario()`, `RecordRunTest`, `ForkRunnerTest`). Today `tests/fixtures/project/vendor` is a symlink to the tool's vendor. Point the fixture at a different vendor directory (one per major) and the same test suite, still run by PHPUnit 11.5, exercises the adapter on another major.
4. Target code runs on the tool's PHP. The tool needs PHP ≥ 8.3: `composer.json` says `>=8.3`, and `infection/infection 0.35.16` needs `^8.3`. So a 10.5 or 11.5 project on PHP 8.1 or 8.2 cannot use the tool, whatever the adapter supports.

---

## 2. Everything under `src/` and `bin/` that touches PHPUnit

Only `src/Runtime/PhpUnitAdapter.php` names PHPUnit symbols. `ForkRunner`, `RecordRun` and `bin/strain-worker` use only the adapter's own API: `boot()`, `build()`, `dependencies()`, `runClass()`, `Outcome` and `UnsupportedSuite`. `SourceInterceptor` relies implicitly on how PHPUnit's `ErrorHandler` behaves (doc comment at line 141).

"internal" means the class or method docblock carries `@internal … not covered by the backward compatibility promise` (checked by reflection on every version). "no tag" means the item is not marked internal but is not documented extension API either.

### 2a. Item × version table

Legend: **=** same; **sig** signature changed; **new-arg** new required constructor argument; **gone** removed; **beh** behaviour changed; **moved** renamed or moved namespace.

| # | Item used by the adapter | Status | 10.5 | 11.5 | 12 | 13 |
|---|---|---|---|---|---|---|
| 1 | `TextUI\Configuration\Builder::build(array $argv)` (also runs `Configuration\Registry::init`) | no tag | = | = | = | = (internally passes the emitter to `Registry::init`) |
| 2 | `Configuration::failOnAllIssues`, `failOn{Risky,Warning,Deprecation,Notice,Incomplete,Skipped,PhpunitDeprecation,PhpunitWarning}`, `doNotFailOn*` | no tag | = (all present in 10.5.67) | = | = | = |
| 2b | `Configuration::failOnPhpunitNotice` / `doNotFailOnPhpunitNotice` (**not read by the adapter**) | no tag | absent | absent | **new** | = 12 |
| 3 | `Configuration::hasConfigurationFile`, `configurationFile`, `source`, `php`, `hasBootstrap`, `bootstrap` | no tag | = | = | = | = |
| 3b | `Configuration::bootstrapForTestSuite` (`<testsuite bootstrap="…">`; **not read**) | no tag | absent | absent | **new** | = 12 |
| 4 | `Configuration::processIsolation`, `noExtensions`, `extensionBootstrappers`, `hasPharExtensionDirectory`, `pharExtensionDirectory` | no tag | = | = | = | = |
| 5 | `Configuration::executionOrder`, `randomOrderSeed`, `resolveDependencies` | no tag | = | = | = | **beh**: order codes extended (`ORDER_DURATION`→`ORDER_DURATION_ASCENDING`, 6–9 new); `randomOrderSeed()` is an alias of the new `randomSeed()` |
| 6 | `TextUI\Configuration\PhpHandler::__construct()`, `handle(Php)` | internal | = | = | = | **new-arg** `__construct(Emitter)` (**first fatal on 13**) |
| 7 | `TextUI\Configuration\TestSuiteBuilder::__construct()`, `build(Configuration)` | internal | = | = | = | **new-arg** `__construct(Emitter, ?TestFileSkipper)` |
| 8 | `TextUI\TestSuiteFilterProcessor::__construct()`, `process(Configuration, TestSuite)` | internal | = | = | = | **new-arg** `__construct(Emitter)` |
| 9 | `Runner\TestSuiteSorter::__construct(?ResultCache)`, `reorderTestsInSuite(Test,int,bool,int)` | internal | = | = | = | **gone/sig**: `__construct(TestRunHistory = new NullTestRunHistory)`, `apply(Test, ReorderPipeline)`; order is built by `Runner\ExecutionOrder\ReorderPipeline::fromConfiguration(order, defects, resolveDependencies, randomSeed)` |
| 10 | `TestSuiteSorter::ORDER_DEFAULT` (0), `ORDER_RANDOMIZED` (1) | internal | = | = | = | = (typed `const int`) |
| 11 | `Runner\ResultCache\NullResultCache` | internal | = | = | = | **gone** (replaced by `Runner\TestRunHistory\NullTestRunHistory`) |
| 12 | `TestRunner\TestResult\Facade::init()`, `shouldStop()` | internal | = | = | = | = |
| 13 | `Runner\DeprecationCollector\Facade::init()` | internal | **gone** (did not exist yet; **only fatal on 10.5**) | = | = | = |
| 14 | `Runner\IssueFilter` (guarded by `class_exists`) | internal | absent | **moved: never existed under this name.** The real class is `PHPUnit\TestRunner\IssueFilter`, so the guard is always false (**existing bug, see §5**) | same as 11 | same as 11; also honours `ignoredByFilter()` |
| 15 | `Runner\PhptTestCase` (only `instanceof` and `getName()`, for the message) | internal | = | = | **moved** to `Runner\Phpt\TestCase` (the message falls back to the class name, cosmetic) | = 12 |
| 16 | `Metadata\Parser\Registry::parser()`, `Parser::forClass`, `forMethod` | internal | = (attributes + annotations) | = (attributes + annotations) | **beh**: attributes only (`AnnotationParser` removed) | = 12 (`AttributeParser` takes the emitter internally) |
| 17 | `MetadataCollection::isRunClassInSeparateProcess()` | no tag | = | = | = | **gone** (the attribute was removed); calling it fatals on every build |
| 18 | `MetadataCollection::isRunTestsInSeparateProcesses`, `isRunInSeparateProcess`, `isNotEmpty` | no tag | = | = | = | = |
| 19 | `Framework\TestCase::valueObjectForEvents`, `name`, `nameWithDataSet`, `requires` | internal (methods) | = | = | = | = |
| 20 | `Framework\TestSuite::run`, `isForTestClass`, `name`, `isEmpty`, `setTests`, iteration | internal (class) | = | = | = | = signatures; **beh**: new `IterativeTestSuite` children (`RepeatTestSuite`, `RetryTestSuite`) for `#[Repeat]`/`#[Retry]`; `run()` seeds RNGs per class and test, and enters and leaves `TimeLimitHandler` |
| 21 | `Framework\ExecutionOrderDependency::isValid`, `targetIsClass`, `getTargetClassName`, `getTarget` | internal | = | = | = | = |
| 22 | `Event\Facade::instance()`, `registerSubscriber()`, `seal()` | internal (class) | = | = | = | = |
| 23 | `Event\Code\Test::id()` | public | = | = | = | = (id format unchanged: identical ids in the end-to-end runs) |
| 24 | Events + `*Subscriber` interfaces: `Test\PreparationStarted`, `Failed`, `Errored`, `PhpunitErrorTriggered`, `Skipped`, `MarkedIncomplete`, `ConsideredRisky`, `PhpWarningTriggered`, `WarningTriggered`, `PhpDeprecationTriggered`, `DeprecationTriggered`, `PhpNoticeTriggered`, `NoticeTriggered`, `PhpunitWarningTriggered`, `PhpunitDeprecationTriggered`, `Finished`, `BeforeFirstTestMethodErrored`, `AfterLastTestMethodErrored`, `TestSuite\Skipped` (+ `TestSuite\TestSuite::name()`) | public | = (all 19 present) | = | = | = |
| 24b | `ignoredByBaseline()`, `wasSuppressed()` on the Php*/User issue events | public | = | = | = | = |
| 24c | `PhpunitWarningTriggered::ignoredByTest()` (`#[IgnorePhpunitWarnings]`; **not read**) | public | absent | absent | **new** | = 12 |
| 24d | `Test\PhpunitNoticeTriggered` (+ subscriber; **not subscribed**) | public | absent | absent | **new** | = 12 |
| 24e | `DeprecationTriggered::ignoredByFilter()` (**read only through IssueFilter**) | public | absent | absent | absent | **new** |

Relied on implicitly, not called (read):

| # | Behaviour | 10.5 | 11.5 | 12 | 13 |
|---|---|---|---|---|---|
| 25 | `Runner\ErrorHandler::enable()` installs PHPUnit's handler only when no handler is set (the assumption in the `SourceInterceptor` comment) | = | = | `enable(TestCase)`; also triggers "global" deprecations | **beh**: installs **even when a handler exists** and chains to it (`previousErrorHandler`), returns `?Throwable`; plus `registerForNonTestCaseContext()` in `Application` |
| 26 | Baseline (`ErrorHandler::useBaseline`) and deprecation triggers (`useDeprecationTriggers`) are configured by `Application`, which the adapter never calls | same gap | same gap | same gap | same gap, plus `addIssueTriggerResolver` and `addDeprecationFilter` |
| 27 | Bootstrap loading: `Application` loads `bootstrap()`; the adapter mirrors it | = | = | **beh**: `BootstrapLoader` also loads `bootstrapForTestSuite()` scripts | = 12 (`BootstrapLoader(Emitter)`) |
| 28 | `Runner\ShutdownHandler` (prints "Premature end" and `exit(2)`s if a test ends the process, in the pid that registered it) | absent | absent | present | present |
| 29 | `Runner\TimeLimit\TimeLimitHandler` (`<phpunit timeout>`, the whole-run limit) | absent | absent | absent | **new**; not initialised by the adapter, so ignored |

Counts of touched items (rows 1–24e) that differ from 11.5:

- **10.5:** 1 hard break (row 13). Rows 2b, 3b, 24c, 24d and 24e are features 10.5 simply lacks, so there is no gap.
- **12:** 0 hard breaks. 1 cosmetic move (row 15), 1 behaviour change (row 16), 4 new items the adapter should read (rows 2b, 3b, 24c, 24d).
- **13:** 6 hard breaks (rows 6, 7, 8, 9, 11, 17). Behaviour changes in rows 5 and 20, new item 24e, the same 4 new items as 12, plus rows 25 and 29.

### 2b. Notes per area the brief asked about

- **Building the suite.** In all four versions `Builder::build()` → `Registry::init()` → `TestSuiteBuilder::build()`. Only 13 changes it, and only by the emitter argument. The fixture built identical test lists and ids on all four.
- **Running and re-running a test.** The adapter calls `TestSuite::run()` on the class suite, and that call shape is the same in all four. Event order is unchanged: outcomes were identical across all 14 probe configurations and all 24 end-to-end configurations. These cover pass, fail, error, setUp error, class-hook error, skip, warning, risky, deprecation, notice, dependency skips, `stopOn*`, warm-up and fork re-runs. Repeat and retry on 13 are the exception, see §4.
- **Event facade and subscribers.** These are the stable part. No subscriber interface changed between 10.5 and 13.
- **Dependencies.** `TestCase::requires()` returns `ExecutionOrderDependency` objects in all four. On 10.5 and 11.5 they come from attributes **and** `@depends` annotations. On 12 and 13 they come from attributes only, because PHPUnit itself ignores doc-comment annotations there. The adapter follows PHPUnit, so it stays correct. The same holds for `@runInSeparateProcess`: on 12+ PHPUnit ignores the annotation, and so does the metadata the adapter reads. `#[RunClassInSeparateProcess]` no longer exists in 13, so PHPUnit runs such classes in-process, and the tolerant adapter agrees (it no longer refuses that fixture class on 13).
- **Data providers.** Represented the same way in all four (`DataProviderTestSuite` children, ids from `nameWithDataSet()`).
- **`stopOn*` / `failOn*`.** `TestResultFacade::shouldStop()` is unchanged. `failOn*` gains only `PhpunitNotice` (12).
- **Extensions.** `extensionBootstrappers()` and `pharExtensionDirectory()` are unchanged, so the refusal keeps working.

---

## 3. Probe logs (first errors)

### 3a. Unmodified adapter (`runtime/` = copy of `src/Runtime/`)

```
=== v10 phpunit.xml
PHPUnit 10.5.67 / PHP 8.4.29
ERROR Error: Class "PHPUnit\Runner\DeprecationCollector\Facade" not found
    at /w/runtime/PhpUnitAdapter.php:141            (boot)

=== v11 phpunit.xml   -> boot ok, build ok, all outcomes as expected (reference)

=== v12 phpunit.xml   -> boot ok, build ok; all 14 configurations give output identical to v11
   only difference: the "PHPT test" message names PHPUnit\Runner\Phpt\TestCase instead of the .phpt path

=== v13 phpunit.xml
PHPUnit 13.5.5 / PHP 8.4.29
ERROR ArgumentCountError: Too few arguments to function PHPUnit\TextUI\Configuration\PhpHandler::__construct(), 0 passed in /w/runtime/PhpUnitAdapter.php on line 130 and exactly 1 expected
```

Next errors on 13, in the order the code would reach them. These come from reflection and reading, not from one-at-a-time runs:

1. `TestSuiteBuilder::__construct()`: ArgumentCountError (needs an Emitter).
2. `NullResultCache`: class not found. `resolveDependencies` defaults to true, so this is always reached.
3. `TestSuiteSorter::reorderTestsInSuite()`: undefined method.
4. `TestSuiteFilterProcessor::__construct()`: ArgumentCountError.
5. `MetadataCollection::isRunClassInSeparateProcess()`: undefined method, on every class.

The tool run end to end with the original adapter on 12 (`bin/strain`, 7 configurations) gave **output identical to 11.5**: the same mutant counts, killed, escaped, timeout and error verdicts, and the same error messages.

### 3b. Tolerant adapter (`runtime-compat/PhpUnitAdapter.php`)

Changes, about 40 lines:

- `DeprecationCollector::init()` guarded by `class_exists`.
- `PhpHandler`, `TestSuiteBuilder` and `TestSuiteFilterProcessor` built through a helper that passes `EventFacade::emitter()` when the constructor wants an `Emitter`.
- On 13, sorting through `ReorderPipeline::fromConfiguration(...)` and `TestSuiteSorter::apply()`.
- `isRunClassInSeparateProcess` guarded by `method_exists`.
- The PHPT message by `method_exists(getName)`.
- The issue filter taken from `PHPUnit\TestRunner\IssueFilter`.

Results:

- The 14 probe configurations give output identical to the original adapter on 11.5, on 10.5, 11.5, 12 and 13. The only differences are a pid-named data set (`phpunit.rand.xml` names its data set after `getmypid()`, by design) and, on 13, the `#[RunClassInSeparateProcess]` class (see §2b).
- End to end, 24 configurations per version (default, mutate, stop, stop-failure, stop-skip, warm, warm-skip, warm-slow*, warmup-fails, issues, issues-explicit, outcomes, bootstrap-open, foreign-wrapper, null-check, order-declared, order-dependent, rerun, skip-alone, slow-hook, cross-class, rand): **identical to the original tool on 11.5** for 10.5, 12 and 13.
  - Only differences: pid-named data sets.
  - `phpunit.stop.xml` once reported the same LogicException at "mutant #65537" instead of "tests with no mutant active". This also differs between two runs on 11.5 itself, so it is ordering between forks, not the version.

### 3c. Targeted probes

**`#[Repeat(3)]` and `#[Retry(3)]` on 13** (`probe13-iter.log`). PHPUnit itself reports 3 repetitions plus one retried test that passed. The tolerant adapter instead:

```
Fixture\TestsIter\IterTest::testRepeated => pass         (3 repetitions collapsed into one id)
Fixture\TestsIter\IterTest::testAfter => pass
Fixture\TestsIter\IterTest::testFlaky => skipped         (wrong: the retry attempt has another event id; PHPUnit says passed)
```

So on 13 the adapter must either refuse `IterativeTestSuite` (`UnsupportedSuite`) or learn repeat and retry semantics.

**Issue filter on 11.5** (`probe11-ignore.log`). A test with `#[IgnoreDeprecations]` triggering `E_USER_DEPRECATED` under `failOnDeprecation`, and a warning from outside `<source>` with `restrictWarnings="true"`:

```
-- original adapter      testIgnoredDeprecation => warned ; testOutsideSourceWarning => warned
-- with TestRunner\IssueFilter: both => pass
-- PHPUnit itself         OK (2 tests, 2 assertions)
```

---

## 4. Per-version findings and estimate

### PHPUnit 10.5 (needs PHP ≥ 8.1; the tool needs ≥ 8.3)

- Breaks: only `DeprecationCollector\Facade` (did not exist yet). Guarding it makes every probe and end-to-end run identical to 11.5.
- Issue filtering: 10.5 has no `IssueFilter`. Its result collector filters by `ignoredByTest`, `ignoredByBaseline`, `ignoreSuppressionOf*` and `restrict{Deprecations,Notices,Warnings}` + `SourceFilter`. The adapter's fallback checks only `wasSuppressed()`. For parity, the fallback should copy those few checks: about 20 lines, read from `v10/…/Runner/TestResult/Collector.php`.
- Target features that stay unsupported: nothing new. Annotations work, because PHPUnit 10 still reads them and the adapter reads PHPUnit's metadata.
- **Size: small** (2–3 version checks). Confidence: **high**. Note that 10.5 is past PHPUnit's regular support window; check the support policy before promising it.

### PHPUnit 12 (needs PHP ≥ 8.3)

- Breaks: none. The unmodified adapter works on the whole fixture.
- Gaps to close:
  1. Subscribe to `PhpunitNoticeTriggered` and add `phpunitNotice` → `failOnPhpunitNotice` to `failingIssues()`. Without it, a mutant that causes a PHPUnit notice is "escaped" where PHPUnit would fail the run.
  2. Honour `PhpunitWarningTriggered::ignoredByTest()` (`#[IgnorePhpunitWarnings]`). Without it, such tests count as warned, which means false kills or false baseline failures.
  3. Load `bootstrapForTestSuite()` scripts, ideally through `BootstrapLoader`, or refuse them. Without it, a project with a per-testsuite bootstrap fails or behaves differently.
  4. PHPT detection message (`Runner\Phpt\TestCase`): cosmetic.
  5. Behaviour inherited automatically, worth a regression test: `ErrorHandler::enable(TestCase)` triggers global deprecations; `ShutdownHandler` `exit(2)` when a test ends the process. The fixture's "mutant ends the process" case agreed with 11.5.
- Target features unsupported by design: doc-comment annotations, which PHPUnit 12 also ignores.
- **Size: small.** Confidence: **high** for the core (run end to end). Medium for the new-feature gaps, which are read but not probed.

### PHPUnit 13 (needs PHP ≥ 8.4.1)

- Breaks (6): Emitter constructor arguments for `PhpHandler`, `TestSuiteBuilder` and `TestSuiteFilterProcessor`; sorter API replaced by `ReorderPipeline` + `apply()`; `NullResultCache` removed; `isRunClassInSeparateProcess` removed. The tolerant copy fixes all six in about 40 lines, after which the full fixture matches 11.5.
- Behaviour that needs real work or a decision:
  1. **`#[Repeat]`/`#[Retry]`** (`IterativeTestSuite`): measured wrong today. Refusing is about 5 lines; real support is a design task. Ids repeat or change per attempt, and `narrow()` must not split a repeat suite.
  2. **`ErrorHandler` chaining**: PHPUnit now installs its handler on top of an existing one and forwards to it. `SourceInterceptor`'s reasoning (line 141) assumes the opposite. The fixture's bootstrap-open and foreign-wrapper cases agreed, but a project whose bootstrap installs its own error handler, as Symfony and Laravel do, needs its own fixture.
  3. **Deprecation filters and issue-trigger resolvers** (`addDeprecationFilter`, `addIssueTriggerResolver`, `ignoredByFilter`) are configured by `Application` only. Like the baseline on all versions, they are not applied, so deprecations PHPUnit would ignore count as issues under `failOnDeprecation`.
  4. **`TimeLimitHandler`** (`<phpunit timeout>`): not initialised, so ignored. Arguably fine, since strain has its own timeouts; document it or refuse it.
  5. Execution-order codes renamed or extended: these pass straight through `ReorderPipeline`.
  6. Everything from the PHPUnit 12 list.
- **Size: medium.** Version-specific code for suite build and sort, plus a decision and tests for repeat/retry and error-handler chaining. Confidence: **medium-high** for the core (run end to end with the tolerant copy). Medium for the behaviour items, which are mostly read.

### Pre-existing gaps on 11.5 found along the way (affect today's users)

1. **The issue filter is never used.** `class_exists(PHPUnit\Runner\IssueFilter::class)` is always false; the class is `PHPUnit\TestRunner\IssueFilter` in 11.5, 12 and 13. `#[IgnoreDeprecations]`, `restrictDeprecations/Notices/Warnings`, `ignoreSuppressionOf*` and the deprecation-trigger settings are therefore ignored. Shown by `probe11-ignore.log`: strain reports "warned" where PHPUnit says OK. This is a one-line fix. Switching to the right class did not change any existing fixture outcome.
2. **Baseline and deprecation triggers are never loaded** (`ErrorHandler::useBaseline`, `useDeprecationTriggers` live in `Application`). So `ignoredByBaseline()` is always false, and a `<source baseline="…">` project fails its baseline run. This is from reading, not probed.
3. **The tool's lock file needs PHP 8.4.1 or newer**, despite `"php": ">=8.3"`. Six locked packages need `>=8.4.1`, for example `symfony/finder v8.2.2`; the lock was resolved in the PHP 8.4 image. `composer install` on PHP 8.3 would fail. Fix it with `config.platform.php = 8.3` or a constraint.

---

## 5. Recommended approach

**One adapter with capability checks, plus one small version-specific seam. No separate adapters per major.**

- About 70% of `PhpUnitAdapter`, namely subscriptions, outcome logic, narrowing, dependency resolution, isolation refusal and `silently()`, is identical across 10.5–13. Only `boot()` and the suite-building half of `build()` differ.
- Put those two parts behind a tiny internal interface. For example, a `SuiteFactory` with `boot(Configuration)` and `buildSorted(Configuration): TestSuite`, with one implementation for 10–12 and one for 13. Everything else uses `class_exists`/`method_exists` checks.
- Decide by `PHPUnit\Runner\Version::majorVersionNumber()` at boot, and refuse any other major with `UnsupportedSuite` (exit 3).

Order:

1. **Fix the 11.5 issue-filter bug and add the version gate.** This fixes today's users, costs about an hour, and needs one new fixture (the probe in `probe11-ignore`).
2. **Test infrastructure for several majors:**
   - Add `tests/fixtures/phpunit-10`, `-11`, `-12` and `-13`, each with its own `composer.json` and `composer.lock` and nothing but `phpunit/phpunit` in it.
   - Choose the fixture's vendor with an environment variable such as `STRAIN_FIXTURE_PHPUNIT=12`. The symlink in `tests/fixtures/project/vendor` and the generated `vendor/autoload.php` in `RecordRunTest` become indirections.
   - The tool's own suite stays on PHPUnit 11.5 and runs unchanged, because the adapter tests already spawn subprocesses.
   - CI matrix: PHP 8.3 × {10.5, 11.5, 12} and PHP 8.4 (and 8.5) × {10.5, 11.5, 12, 13}, with one Docker image per PHP version (`php:8.3-cli`, `php:8.4-cli` + pcntl, like `docker/Dockerfile`).
   - Effort: 1–2 days.
3. **PHPUnit 12:** the four gaps above plus fixtures for PHPUnit notices, `#[IgnorePhpunitWarnings]` and a testsuite bootstrap. About 1 day.
4. **PHPUnit 10.5:** the guard plus the collector-equivalent fallback filter. Half a day. It is cheap, so it can come earlier if users ask for it.
5. **PHPUnit 13:** the seam, the build and sort implementation (already prototyped), refusing `#[Repeat]`/`#[Retry]` at first, a fixture with a bootstrap that installs an error handler, and a decision on `timeout` and deprecation filters. 2–4 days.

Target-project features that would stay unsupported:

| | 10.5 | 11.5 | 12 | 13 |
|---|---|---|---|---|
| process isolation, PHPT, extensions | refused (as today) | refused | refused | refused |
| baseline file, deprecation triggers | not applied (as today on 11) | not applied | not applied | not applied, plus deprecation filters |
| `#[Repeat]` / `#[Retry]` | n/a | n/a | n/a | refuse first; support later |
| `<phpunit timeout>` run limit | n/a | n/a | n/a | ignored (document) |
| PHP below 8.3 (tool requirement) | unsupported, although PHPUnit allows 8.1 | unsupported, although PHPUnit allows 8.2 | — | — |

---

## 6. Not verified

- The 13 error chain after the first error was derived from reflection, not run one at a time.
- PHPUnit-12 notices, `#[IgnorePhpunitWarnings]`, testsuite bootstraps, baselines, deprecation filters, `timeout` and an error-handler-installing bootstrap on 13 were read, not probed.
- Everything ran on PHP 8.4.29 only. 12 was not tried on PHP 8.3, and nothing was tried on 8.5.
- The tool's own test suite was not run, against any version (as instructed).
- Only the latest minor of each major was checked. Earlier 12.x and 13.x minors may differ, for example in when `PhpunitNoticeTriggered`, `Phpt\TestCase`, `ReorderPipeline` or repeat/retry appeared; the changelogs were not checked for that.
- PHPUnit's support policy for 10.5 was not checked.
