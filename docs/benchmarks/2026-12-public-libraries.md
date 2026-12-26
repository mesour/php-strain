# Validation: php-strain and Infection on public libraries (December 2026)

Does php-strain give a mutant the same state as Infection? Both tools ran once on seven public libraries with the same
mutators and tests, and their reports were compared mutant by mutant. **Of 14,634 common mutants, 14,477 (98.9 %) have
the same state.** Every difference has a class and a note in
[data/2026-12-public-libraries](data/2026-12-public-libraries). No times were compared.

## Conditions

- php-strain at commit `4120867`, Infection 0.35.16 (phar), PHP 8.4 with PCOV (used by Infection's initial run only).
  A later run at `16c1f24` gave every mutant of every library the same state.
- Apple M4, Docker Desktop with 10 CPUs and 9.7 GiB, shared with other containers. So each tool had 4 processes and a
  container limited to 3500 MB, without network. Infection's main process had `memory_limit=3000M`; the tests had 512M.
- Infection's side is from the first run; php-strain ran again after the bugs below were fixed. Then both ran once more
  on the files with different states, which gives the column `repeat` of the tables.
- The configuration is the library's own, reduced to `source`, `mutators`, `phpUnit`, `bootstrap` and `testFramework`;
  money and math have none and ran with Infection's default mutators on `src`.
  Dropped: `timeout` (both use the default of 10 s), `staticAnalysisTool` (php-strain has none), `logs`, the minimum
  scores and `threads`.
- [bench/public/README.md](../../bench/public/README.md) says how to run it again.

## Libraries

| library | version | PHPUnit | tests |
|---|---|---|---|
| paragonie/constant_time_encoding | v3.1.5 | 11.5.58 | 138 |
| moneyphp/money | v4.10.1 | 10.5.67 | 2,429 |
| brick/math | 1.0.0 | 11.5.58 | 24,803 |
| markuspoerschke/iCal | 2.18.0 | 10.5.62 | 101 |
| coduo/php-matcher | 6.0.18 | 10.5.67 | 751 |
| CuyZ/Valinor | 2.8.1 | 11.5.57 | 2,974 |
| giggsey/libphonenumber-for-php | 9.0.46 | 10.5.67 | 6,326 |

The commits are in `bench/public/libraries.json`. brick/math ran with `CALCULATOR=GMP`: with its native calculator the
suite takes minutes, and most mutants would only time out.

**Left out:** thephpleague/commonmark 2.11.5, because one of its 6,912 tests needs the network.

## Results

Both tools ended with exit code 0 on every library. States are killed / escaped / timed out / error / not covered.

| library | Infection | php-strain | unsupported | common | same state |
|---|---|---|---|---|---|
| constant_time_encoding | 1465 / 314 / 11 / 4 / 255 | 1439 / 298 / 11 / 0 / 241 | 76 | 1989 | 1982 (99.65 %) |
| money | 940 / 113 / 0 / 3 / 94 | 906 / 95 / 0 / 0 / 39 | 164 | 1040 | 980 (94.23 %) |
| math | 1442 / 167 / 5 / 9 / 580 | 1270 / 169 / 5 / 0 / 564 | 262 | 2006 | 1991 (99.25 %) |
| iCal | 526 / 69 / 1 / 1 / 71 | 359 / 60 / 0 / 0 / 46 | 209 | 465 | 463 (99.57 %) |
| php-matcher | 1054 / 235 / 0 / 5 / 109 | 1012 / 231 / 0 / 0 / 104 | 207 | 1346 | 1343 (99.78 %) |
| Valinor | 5576 / 105 / 3 / 39 / 32 | 4957 / 103 / 3 / 0 / 26 | 1263 | 5069 | 5020 (99.03 %) |
| libphonenumber | 2467 / 420 / 12 / 1 / 152 | 2411 / 409 / 18 / 0 / 148 | 369 | 2719 | 2698 (99.23 %) |

Infection also skipped 289 mutants of libphonenumber, whose tests take longer than the limit. In php-strain 6 mutants of
money and 6 of Valinor were `out-of-reach`. Its fallback run took 7 tests of math and 7 of libphonenumber for process
isolation, and 5 of Valinor and 2 of libphonenumber because they do not pass when run again in the same process.

## Differences

The tables have 1,431 rows. 1,274 of them are about a mutant in one tool only (935 are `unsupported` in php-strain), and
157 about a mutant with two different states:

| difference | mutants | why |
|---|---|---|
| Infection `error`, php-strain `killed` | 64 | A child that ends in a fatal error is `killed` in php-strain. Both count as detected. |
| Infection `escaped` or `uncovered`, php-strain another state | 61 | Infection follows `@covers` and `@codeCoverageIgnore` and leaves out tests that do run the code (money 57, math 4). |
| Infection `escaped`, php-strain `killed` | 8 | Infection writes a mutated `a \|\| b \|\| c` as `a \|\| b && c`, without the parentheses it needs, and so tests another expression (constant_time_encoding 7, php-matcher 1). |
| Infection `killed`, php-strain `escaped` | 12 | libphonenumber: its whole suite passes with each of these mutants. Why Infection's run fails was not traced; 9 of them changed state in Infection's second run. |
| **Infection `killed`, php-strain `escaped`** | 7 | **php-strain is wrong.** A data provider fills a static value before any mutant is active (money 1, math 2, libphonenumber 4). |
| **Infection `killed`, php-strain `escaped`** | 3 | **php-strain is wrong.** `break` → `continue` in a `switch` only causes a warning while PHP compiles the file, which php-strain does before the tests (libphonenumber). |
| one of them `timeout` | 2 | Mutants that loop: the time limit, the memory limit or a failing test can come first (iCal, libphonenumber). |

The reasons were checked on samples: the mutant was written into a copy of the library and its whole suite run with plain
PHPUnit. All 12 mutants of the fourth row and at least one of every other `killed`/`escaped` group were checked. The last
two groups marked wrong are in the README's Known limitations.

## Bugs found and fixed

- **The warm-up hid mutants.** It fills static caches, and a mutant in the code that fills them then changed nothing:
  57 mutants of Valinor and 7 of money were `escaped` by mistake.
- **Code that runs once per process was tried with one test only,** the first that needed it, though another test
  detects the mutant (found on libphonenumber).

Every escaped mutant is now decided again in a process where no test ran before. In the final run that corrected 102
mutants of libphonenumber, 57 of Valinor and 6 of money. It makes a run longer. Against a first version of the step,
which decided again only the mutants whose code never ran after the warm-up, single runs took from about 2 % (math) to
two thirds (php-matcher) longer, libphonenumber 29 %.
