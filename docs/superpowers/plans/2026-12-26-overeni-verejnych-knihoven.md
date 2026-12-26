# Validation on Public Libraries Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** For each of the eight candidate libraries, either php-strain finishes and every state that differs from Infection's is explained, or the document says concretely why the library is out.

**Architecture:** `bench/public/` holds pinned libraries, a script that prepares them and a script that runs both tools on one of them and compares. Differences of the first run are run again to separate unstable mutants from stable ones; the stable ones are classified by hand. Bugs of php-strain are fixed with a test, and the final commit is run again over every library.

**Tech Stack:** Bash, PHP 8.4 in Docker, Composer, Infection 0.35.16 (`infection.phar`), PCOV; the existing `bench/compare.php` and `bench/Dockerfile`.

**Spec:** `docs/superpowers/specs/2026-12-25-verejne-knihovny-design.md`. This plan covers phase 1 (validation). Phase 2 (measurement, the README's performance numbers) gets its own plan: which libraries it measures is the result of this one.

## Where this starts

Traces of an earlier, uncommitted attempt exist: commits `80aee73`..`a29ca23` fix problems found on Valinor, the README names memory needs of three libraries, and local images `strain-bench-public` and `strain-bench-public-base` exist. No scripts, reports or comparisons of it were found. Nothing of it counts as a result here; the images are rebuilt from the committed Dockerfile.

## Global Constraints

- Inclusion: PHPUnit 10.5–13, PHP 8.4, the suite green with no mutant in the container without network. A library that does not meet this is out, with the reason in the document.
- Libraries are not changed. The only file added to a copy is the derived configuration `strain-bench.json5`.
- Every library is pinned to a tag and commit; its dependencies to a lock file.
- Infection is 0.35.16, `infection.phar`, SHA-256 `151ebb47ad0d5b74529c35cc774d370e33f94496e337ba05f7e166452fdaa649`, run with `--with-uncovered`, coverage from PCOV, no Xdebug.
- Both tools run with 9 processes, the same configuration file and the same `memory_limit=512M` from an ini file (the README: brick/math, Valinor and libphonenumber need it; `-d` does not reach php-strain's workers).
- One library and one tool at a time: parallel runs would cause timeouts and so false differences. Preparing libraries may run in parallel, at most four at once.
- Times are not reported in this phase.
- A failed run is never compared, and a missing or partial report never reads as agreement.
- The document is English and public. It names no private project and no local path.
- Existing checks stay green: `./dev vendor/bin/phpunit` and `STRAIN_INI=production ./dev vendor/bin/phpunit`, one after another (both write into the same fixture directories).
- Work on `main`, focused commits, no push, no tags.

**Two deviations from the spec, for approval.** The spec keeps a library's own configuration and redirects only `tmpDir`. This plan also drops:

- `logs`, `minMsi`, `minCoveredMsi`, `threads` and `staticAnalysisTool`: Valinor's `phpstan` would let Infection kill mutants by static analysis, which php-strain does not do, and a missed minimum gives exit code 1.
- `timeout`: `coduo/php-matcher` sets 1000 s, so every endless loop could hold an Infection process for up to that long. Both tools use the default of 10 s.

## Review Focus

1. A library's configuration with an empty object (`"mutators": {"@default": true, "X": {}}`), comments or trailing commas: the derived file keeps `{}` an object and stays valid. Owned by Task 1.
2. A tool that fails or is stopped: no `compare.txt`, exit code 1, the log named. Owned by Task 3.
3. Two mutants of one line and mutator that differ the same way: both are counted, and if only one repeats, only one is stable. Owned by Task 4.
4. A suite that writes into its own directory: it can, in a copy that is thrown away; the prepared copy stays unchanged. Owned by Task 3.
5. A run that never ends: stopped after the limit, no container left behind. Owned by Task 3.

## Libraries

Latest releases as of 2026-12-26, checked on GitHub:

| name | repository | tag | commit | PHPUnit | own config | lock |
|---|---|---|---|---|---|---|
| `constant-time` | `paragonie/constant_time_encoding` | `v3.1.5` | `ceed38ba49d98b85808edfc4f04750ff61eb9739` | `^9\|^10\|^11` | `infection.json.dist` | ours |
| `money` | `moneyphp/money` | `v4.10.1` | `bb4fb84b5c1183e9c9a1c801d8d90ba7104e7e7a` | `^10.5.9` | none | ours |
| `math` | `brick/math` | `1.0.0` | `2effe05d2177c451b86c6a073196a4034c02f211` | `^11.5` | none | ours |
| `ical` | `markuspoerschke/iCal` | `2.18.0` | `3b5c4e1c8b1046a16dbfef40cb647b80acb45dec` | `^10.5` | `infection.json` | its own |
| `matcher` | `coduo/php-matcher` | `6.0.18` | `c399b55955ce3186dba356b05571c5ca6cfa02c1` | `^10.5` | `infection.json` | ours |
| `commonmark` | `thephpleague/commonmark` | `2.11.5` | `e2a3df68b1ab87afda1929016432f63f9c429809` | up to `^13.0` | none | ours |
| `valinor` | `CuyZ/Valinor` | `2.8.1` | `4fbc7a331c46fcdee3125f2ede25c6188a26e182` | `^11.5` | `infection.json.dist` | its own |
| `libphonenumber` | `giggsey/libphonenumber-for-php` | `9.0.46` | `656d778c295d086af87171ef2055712ece453852` | `^10.5.45` | `infection.json5` | ours |

`math` needs `CALCULATOR` in the environment, or its bootstrap exits with 1. It runs with `CALCULATOR=GMP`: with `Native`, the calculator written in PHP, its suite took 7.5 minutes instead of 4 seconds, and at a limit of 10 s most mutants would end as timeouts.

## File Structure

- `bench/public/libraries.json` — the table above as data (new).
- `bench/public/Dockerfile` — base image: `php:8.4-cli`, the extensions, Composer, the memory limit (new).
- `bench/public/config.php` — derives `strain-bench.json5` from a library's own configuration (new).
- `bench/public/prepare.sh` — clones, installs, configures and checks one or more libraries (new).
- `bench/public/locks/<name>.lock` — lock files of the libraries that ship none (new).
- `bench/public/verify.sh` — runs both tools on one library and compares; also the second run over the differing files (new).
- `bench/public/differences.php` — turns one or two comparisons into a table of differences (new).
- `bench/public/README.md` — how to repeat it (new).
- `tests/Bench/PublicConfigTest.php`, `tests/Bench/DifferencesTest.php` (new).
- `docs/benchmarks/2026-12-public-libraries.md` — the public document (new).
- `docs/benchmarks/data/2026-12-public-libraries/<name>.tsv` — every difference with its class (new).

---

### Task 1: The library list and the derived configuration

**Files:**
- Create: `bench/public/libraries.json`, `bench/public/config.php`
- Test: `tests/Bench/PublicConfigTest.php`

**Interfaces:**
- Produces: `libraries.json`: a list, in the order of the table, of `{"name", "repository", "tag", "commit", "lock": "own"|"ours", "env": {NAME: value}}`; `env` is `{}` except for `math`.
- Produces: `php bench/public/config.php <library dir>` writes `<library dir>/strain-bench.json5` and prints the name of the file it was derived from, or `none`. Exit code 0, or 2 with a message on stderr.

- [ ] **Step 1: Write the failing tests.** Each runs the script on a temporary directory, as `CompareTest` runs `compare.php`:
  - `testKeepsOnlyWhatBothToolsShare`: input has `source` (`directories`, `excludes`), `mutators`, `phpUnit`, `bootstrap`, `testFramework`, `timeout: 1000`, `threads: "max"`, `minMsi`, `minCoveredMsi`, `staticAnalysisTool`, `logs`, `tmpDir`, `$schema`. The decoded output has exactly the keys `source`, `mutators`, `phpUnit`, `bootstrap`, `testFramework`, `tmpDir`; the first five equal the input's, `tmpDir` is `/work/infection`.
  - `testKeepsEmptyObjects` (Review Focus 1): JSON5 input with a comment, a trailing comma and `"mutators": {"@default": true, "Plus": {}}`; the output text contains `"Plus": {}`.
  - `testWithoutAConfigurationUsesSrcAndDefaultMutators`: prints `none`; the output equals `{"source": {"directories": ["src"]}, "mutators": {"@default": true}, "tmpDir": "/work/infection"}`.
  - `testTakesTheFirstNameInfectionWould`: with `infection.json5` and `infection.json.dist` present, prints `infection.json5`.
  - `testRefusesAnInvalidConfiguration`: exit code 2, no `strain-bench.json5` written.
  - `testEveryLibraryIsPinned`: `libraries.json` has 8 entries with unique names, and every `commit` matches `/^[0-9a-f]{40}$/`.
- [ ] **Step 2: Run them.** `./dev vendor/bin/phpunit tests/Bench/PublicConfigTest.php`. Expected: FAIL, the script does not exist.
- [ ] **Step 3: Implement.** Names in the order `infection.json5`, `infection.json5.dist`, `infection.json`, `infection.json.dist`. Decode with `Json5Decoder::decode($text, false)`, so objects stay objects; write with `JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES`.
- [ ] **Step 4: Run them again.** Expected: PASS.
- [ ] **Step 5: Commit** `Pin the public libraries and derive their configuration`.

### Task 2: Preparing the libraries

**Files:**
- Create: `bench/public/Dockerfile`, `bench/public/prepare.sh`, `bench/public/locks/*.lock`

**Interfaces:**
- Consumes: Task 1's `libraries.json` and `config.php`.
- Produces: the image `strain-bench-public`.
- Produces: `bench/public/prepare.sh <work dir> [name…]` (default: all). It leaves `<work dir>/infection.phar`, `<work dir>/libraries/<name>/` (checkout, `vendor/`, `strain-bench.json5`) and `<work dir>/prepare/<name>.txt`, whose last line is `ready` or `out: <reason>`. Exit code 0 when every named library has such a line, else 1.

- [ ] **Step 1: Write the Dockerfile.** From `php:8.4-cli`: `pcntl`, `bcmath`, `gmp`, `intl`, `mbstring`, `zip`, `git`, `unzip`, Composer from `composer:2`, and `$PHP_INI_DIR/conf.d/zz-memory.ini` with `memory_limit=512M`.
- [ ] **Step 2: Write `prepare.sh`.** It refuses a work directory inside the repository. Per library:
  1. Build `strain-bench-public-base` from this Dockerfile and `strain-bench-public` from `bench/Dockerfile` with `BASE=strain-bench-public-base PCOV=1 XDEBUG=0`, once for the whole call.
  2. Download the phar once and check its SHA-256; a mismatch deletes it and ends with exit code 1.
  3. Clone, check out the commit, and require `git rev-parse HEAD` to equal it.
  4. With `lock: ours`, copy `locks/<name>.lock` to `composer.lock`. With `--update-locks`, run `composer update` instead and copy the new lock back to `locks/`.
  5. In the image: `composer install --no-interaction --no-progress --no-scripts`. `--no-scripts` because php-matcher's scripts install four more tools.
  6. Run `config.php` in the image, with this repository mounted read-only at `/strain`.
  7. The check: in a fresh container with `--network none` and the library's `env`, copy the library to `/project` and run `php vendor/bin/phpunit --no-coverage` there. Exit code 0 → `ready`; anything else → `out: suite exits with <code>`, with the output kept above that line.
- [ ] **Step 3: Check the script.** `bash -n bench/public/prepare.sh`, then `bench/public/prepare.sh --update-locks <work dir> constant-time`. Expected: exit code 0, last line `ready`, `locks/constant-time.lock` exists.
- [ ] **Step 4: Prepare the rest,** four at a time, with `--update-locks`. Expected: a last line for each of the eight.
- [ ] **Step 5: Look at every `out`.** A cause in our environment (a missing extension, `--no-scripts`) is fixed in the Dockerfile or the script and prepared again. A suite that needs the network or a change of the library stays out.
- [ ] **Step 6: Check that it repeats.** Prepare `constant-time` and `money` into a second, empty work directory without `--update-locks`. Expected: `ready` for both, `git status --short bench/public/locks` empty.
- [ ] **Step 7: Commit** `Prepare the public libraries from pinned commits and locks`.

### Task 3: Running both tools on one library

**Files:**
- Create: `bench/public/verify.sh`

**Interfaces:**
- Consumes: Task 2's work directory and image.
- Produces: `bench/public/verify.sh <work dir> <name>`. Environment: `TOOLS` (default `infection strain`), `VERIFY_TIMEOUT` (seconds per tool, default 7200), `VERIFY_FILTER` (comma-separated paths for both tools' `--filter`), `VERIFY_OUT` (default `<work dir>/results/<name>`).
- Produces in `VERIFY_OUT`: `infection.json`, `infection.log`, `infection.exit`, `strain.json`, `strain.log`, `strain.exit`, `manifest.json`, `fallback.json`, `compare.txt`, `commit.txt`. Exit code 0 when `compare.txt` was written, 1 when a tool failed, 2 for wrong usage.

- [ ] **Step 1: Write the script.** What is fixed:
  - Each tool runs in a new container: `--rm --network none`, a name of its own, the library read-only at `/library`, copied to `/project` in the container before the start; this repository read-only at `/strain`; `--tmpfs /work`; the library's `env`.
  - Infection: `php /work-dir/infection.phar --configuration=strain-bench.json5 --threads=9 --no-progress --no-interaction --logger-json=/out/infection.json --with-uncovered --initial-tests-php-options='-d pcov.enabled=1'`.
  - php-strain: `php /strain/bin/strain --configuration=strain-bench.json5 --threads=9 --tmp-dir=/work/strain --log-json=/out/strain.json --no-progress --show-fallback`; then `cache/manifest.json` and `fallback.json` are copied out, also after a failure.
  - Each tool runs under `timeout --kill-after=30 $VERIFY_TIMEOUT`; exit code 124 or 137 is reported as `stopped after <n> s`. A trap removes the container by its name when the script is interrupted.
  - Before a tool runs, its old files and `compare.txt` in `VERIFY_OUT` are deleted. With `TOOLS=strain`, the stored `infection.json` is used, and only if `infection.exit` is `0`.
  - `compare.php` runs only when both `.exit` files are `0` and both reports decode as JSON.
  - It refuses to run when `git status --porcelain src bin composer.lock` is not empty, and writes `git rev-parse HEAD` to `commit.txt`.
- [ ] **Step 2: Run it on the smallest library.** `bench/public/verify.sh <work dir> constant-time`. Expected: exit code 0, both `.exit` files `0`, `compare.txt` with `Common mutants:` above 0.
- [ ] **Step 3: Check a stopped run** (Review Focus 2 and 5). `VERIFY_TIMEOUT=1 VERIFY_OUT=<work dir>/results/stopped bench/public/verify.sh <work dir> constant-time`. Expected: exit code 1, `stopped after 1 s`, no `compare.txt`, and `docker ps -a` shows none of the script's containers.
- [ ] **Step 4: Check that the prepared copy did not change** (Review Focus 4). Take `find . -type f -exec shasum {} + | sort | shasum` in `<work dir>/libraries/constant-time` before and after a run. Expected: equal.
- [ ] **Step 5: Commit** `Run Infection and php-strain on a pinned library and compare`.

### Task 4: Separating stable from unstable differences

**Files:**
- Create: `bench/public/differences.php`
- Modify: `bench/public/verify.sh`
- Test: `tests/Bench/DifferencesTest.php`

**Interfaces:**
- Consumes: `compare.txt`, whose lines after `Differences:` read `  <file>:<line> <mutator> <infection>→<strain>`, with `none` for a missing side.
- Produces: `php bench/public/differences.php <compare.txt> [<second compare.txt>]` prints a TSV with the header `file	line	mutator	infection	strain	repeat`. `repeat` is `stable`, `changed`, or `-` (a side is `none`, or no second file). Exit code 0; 2 when a file has no `Differences:` line.
- Produces: `php bench/public/differences.php --files <compare.txt>` prints the unique files of the state differences (neither side `none`), joined by commas.
- Produces: `bench/public/verify.sh --repeat <work dir> <name>` runs both tools with that list as `VERIFY_FILTER` into `<VERIFY_OUT>/repeat/`, then writes `<VERIFY_OUT>/differences.tsv`. With no state difference it runs nothing and writes the table from the first comparison.

- [ ] **Step 1: Write the failing tests:**
  - `testDifferenceThatRepeatsIsStable`: the same line in both files → `stable`.
  - `testDifferenceThatIsGoneOrHasOtherStatesIsChanged`: absent from the second → `changed`; `escaped→killed` first and `timeout→killed` second → `changed`.
  - `testEqualLinesAreCountedOneByOne` (Review Focus 3): a line twice in the first file and once in the second → one `stable`, one `changed`.
  - `testMutantOfOneToolIsNotRepeated`: `escaped→none` → `-`, and its file is not in `--files`.
  - `testLinesOnlyInTheSecondRunAreIgnored`: they add no row.
  - `testRefusesATruncatedComparison`: no `Differences:` line → exit code 2, nothing on stdout.
- [ ] **Step 2: Run them.** `./dev vendor/bin/phpunit tests/Bench/DifferencesTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** the script and `--repeat`.
- [ ] **Step 4: Run them again.** Expected: PASS.
- [ ] **Step 5: Run `--repeat` on `constant-time`.** Expected: `differences.tsv` has as many rows as `compare.txt` has differences.
- [ ] **Step 6: Commit** `Tell stable differences from unstable ones by a second run`.

### Task 5: The first run over every library

**Files:**
- Create: `docs/benchmarks/2026-12-public-libraries.md`

**Interfaces:**
- Consumes: Tasks 2 to 4.
- Produces: `<work dir>/results/<name>/` for every `ready` library; the document's sections `Conditions`, `Libraries`, `Results`, `Differences`, `Libraries left out`.

- [ ] **Step 1: Run `verify.sh` and then `verify.sh --repeat`** for every `ready` library in the table's order, one after another, in the background. No other benchmark or test suite runs meanwhile.
- [ ] **Step 2: Handle a failed run by its cause:**
  - php-strain fails: a finding for Task 6. The next library goes on.
  - Infection fails with its own error: the library is out, with the message.
  - Stopped after 7200 s: run once more with `VERIFY_TIMEOUT=21600`. If it is stopped again, the library is out, with that reason; for php-strain it is a finding too.
- [ ] **Step 3: Write the document.** `Conditions`: machine, Docker's CPUs and memory, PHP, Infection, the php-strain commit, the memory limit, the dropped configuration keys and why. `Libraries`: tag, commit, installed PHPUnit version, number of tests. `Results`, one row per library: both exit codes, mutants by state for each tool, unsupported and out-of-reach, tests in the fallback run by reason (from `fallback.json`), common mutants, agreement, stable and changed differences. `Libraries left out`: each with its reason.
- [ ] **Step 4: Check the numbers.** Every number in `Results` is read again from the files in `results/`, not from notes.
- [ ] **Step 5: Commit** `Report the first validation run on public libraries`.

### Task 6: Classifying the differences and fixing php-strain

**Files:**
- Create: `docs/benchmarks/data/2026-12-public-libraries/<name>.tsv`
- Modify: `docs/benchmarks/2026-12-public-libraries.md`; for a bug, the file at fault in `src/` and its test; for a limitation, `README.md` and `CHANGELOG.md`

**Interfaces:**
- Consumes: `differences.tsv` of every library.
- Produces: the same table with two more columns, `class` and `note`. `class` is one of:

| class | when |
|---|---|
| `strain-bug` | php-strain's state is wrong; `note` names the fixing commit |
| `infection` | Infection's state is wrong or unstable |
| `unstable-test` | the test's result changes with no mutant or with the same mutant |
| `coverage` | the mutant exists in one tool only, or is `uncovered` in one only |
| `documented` | a difference the README already describes, e.g. a fatal error is `killed` here and `error` in Infection; `note` names the section |

- [ ] **Step 1: Classify the `changed` rows.** Read both runs' reports to see which tool changed its state: only Infection → `infection`; only php-strain → run php-strain on that file three more times. Still changing: treat it as a finding, unless the test itself is shown to be unstable.
- [ ] **Step 2: Group the `stable` rows** by mutator and pair of states. In each group, check up to five mutants, from different files where possible, against the truth: apply the mutation by hand in a disposable copy and run the library's whole suite with plain PHPUnit. A failing suite means `killed`, a passing one `escaped`.
- [ ] **Step 3: Classify each group** by what the check showed. When the checked mutants of a group disagree, the group is split and each part checked again. A row nobody can explain is not given a class: it is a finding.
- [ ] **Step 4: Fix each finding on its own,** with superpowers:systematic-debugging:
  1. Reduce it to a fixture in `tests/fixtures/` and a failing test next to the tests of the code at fault.
  2. Fix it, and run the test.
  3. Run the suite with both inis, and `./dev php bin/test-matrix` when `src/Runtime` or `src/Compiler` changed.
  4. Run php-strain alone on the library (`TOOLS=strain`) and see the difference gone.
  5. Commit, with the library and version in the message and an entry in `CHANGELOG.md` when a user can see the change.
- [ ] **Step 5: A limitation instead of a fix** is allowed only when the state cannot be right by design. It is described in the README's Known limitations with a small example, and the user is asked before it is accepted.
- [ ] **Step 6: Check completeness.** Every row of every table has a class, and every `strain-bug` a commit. Expected: `awk -F'\t' 'NR>1 && $7==""'` prints nothing for each file.
- [ ] **Step 7: Commit** the tables and the `Differences` section: per library and class, the count and one example.

### Task 7: The final run and the documentation

**Files:**
- Create: `bench/public/README.md`
- Modify: `docs/benchmarks/2026-12-public-libraries.md`, `README.md`, `CHANGELOG.md`, `bench/README.md`

**Interfaces:**
- Consumes: the final commit of Task 6, Infection's stored reports of Task 5.
- Produces: the results the measurement plan starts from: the list of libraries that passed.

- [ ] **Step 1: Run php-strain again on every library** at the final commit (`TOOLS=strain`), one after another, then `--repeat` where state differences remain. All `commit.txt` files must hold the same commit.
- [ ] **Step 2: Compare with the tables of Task 6.** A new stable difference goes back to Task 6, and this step starts over. Expected at the end: no stable difference without a class, and none of class `strain-bug`.
- [ ] **Step 3: Update `Results`** in the document to this run, and say that Infection's side is from the first run.
- [ ] **Step 4: Update the README.** The introduction says that agreement "was measured on one module of one project only": replace it with the libraries, the common mutants and the agreement, linked to the document. Performance stays as it is until the measurement.
- [ ] **Step 5: Write `bench/public/README.md`:** the commands of `prepare.sh` and `verify.sh` in order, what each output file is, how to add a library. Add `public/` to the file list of `bench/README.md`.
- [ ] **Step 6: Run the suite with both inis.** Expected: both pass.
- [ ] **Step 7: Commit** `Document the validation on public libraries`.

## Done when

- Each of the eight libraries is in `Results` or in `Libraries left out` with a concrete reason.
- Every difference has a class, and no `strain-bug` is open.
- `prepare.sh` and `verify.sh` repeat the run from a clean work directory.
- The suite passes with both inis at the final commit.
