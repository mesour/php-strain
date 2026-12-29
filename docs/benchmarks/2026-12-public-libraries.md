# Validation: php-strain and Infection on public libraries (December 2026)

Does php-strain give a mutant the same state as Infection? Both tools ran once on seven public libraries with the same
mutators and tests, and their reports were compared mutant by mutant. **Of 14,634 common mutants, 14,477 (98.9 %) have
the same state.** Every difference has a class and a note in
[data/2026-12-public-libraries](data/2026-12-public-libraries). Times were measured later, see
[Performance](#performance).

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

## Performance

Measured on 2026-12-28 and 29 with `bench/public/measure.sh`: three runs of each tool, alternating, each in a new
container. The tables give the median and, in brackets, the three runs in order. Every single run is in
[performance.tsv](data/2026-12-public-libraries/performance.tsv).

**Rows with †** are php-strain at commit `5815335`, the others at `9f2683e`. In between, only the rule for re-running a
timed-out mutant changed, see [What the re-run rule changed](#what-the-re-run-rule-changed). It matters with two or more
processes and where mutants time out: of the rows without †, that is math only (5 timeouts), whose php-strain time may
now be lower.

**Wall time in seconds.** The last column is php-strain against Infection. **On libphonenumber php-strain was not
faster.**

| library | processes | Infection | php-strain | php-strain is |
|---|---|---|---|---|
| constant_time_encoding † | 4 | **48.7** (50.2 / 48.5 / 48.7) | **34.7** (34.7 / 35.5 / 34.4) | 1.4× faster |
| constant_time_encoding * | 1 | **192.1** (194.9 / 192.1 / 177.8) | **119.2** (118.8 / 119.2 / 120.7) | 1.6× faster |
| money * | 4 | **20.2** (21.8 / 20.2 / 16.6) | **4.7** (4.7 / 5.5 / 4.4) | 4.3× faster |
| money * | 1 | **46.9** (47.2 / 46.7 / 46.9) | **9.0** (9.4 / 8.9 / 9.0) | 5.2× faster |
| math | 4 | **270.7** (313.4 / 270.5 / 270.7) | **49.9** (50.5 / 49.6 / 49.9) | 5.4× faster |
| iCal | 4 | **8.2** (8.2 / 8.3 / 8.2) | **3.1** (3.1 / 3.1 / 3.1) | 2.6× faster |
| iCal | 1 | **25.1** (25.1 / 25.1 / 25.4) | **4.3** (4.3 / 4.4 / 4.3) | 5.8× faster |
| php-matcher * | 4 | **35.4** (32.5 / 35.4 / 39.5) | **21.6** (21.6 / 21.6 / 24.0) | 1.6× faster |
| php-matcher * | 1 | **111.2** (111.2 / 109.4 / 113.0) | **70.7** (70.7 / 84.8 / 64.7) | 1.6× faster |
| Valinor † | 4 | **222.4** (225.6 / 183.7 / 222.4) | **92.3** (92.2 / 92.3 / 93.3) | 2.4× faster |
| libphonenumber † | 4 | **345.9** (345.9 / 391.6 / 340.8) | **349.5** (349.5 / 351.2 / 347.7) | **1.01× slower** |

**CPU time in seconds and peak memory in MiB,** both of the whole container.

| library | processes | Infection CPU | php-strain CPU | Infection memory | php-strain memory |
|---|---|---|---|---|---|
| constant_time_encoding † | 4 | **189.1** (194.4 / 188.3 / 189.1) | **128.9** (128.9 / 132.4 / 128.0) | **742** (821 / 742 / 741) | **354** (354 / 352 / 354) |
| constant_time_encoding * | 1 | **197.3** (199.9 / 197.3 / 183.5) | **119.2** (118.6 / 119.2 / 120.4) | **534** (503 / 534 / 537) | **258** (258 / 258 / 265) |
| money * | 4 | **64.8** (68.7 / 64.8 / 58.4) | **11.5** (11.5 / 13.2 / 11.2) | **1,691** (1,691 / 1,612 / 1,796) | **1,168** (1,168 / 1,155 / 1,287) |
| money * | 1 | **48.4** (48.9 / 48.4 / 48.4) | **8.9** (9.3 / 8.8 / 8.9) | **861** (861 / 861 / 837) | **775** (686 / 799 / 775) |
| math | 4 | **1,027.4** (1,142.4 / 1,026.5 / 1,027.4) | **123.5** (125.2 / 122.6 / 123.5) | **2,816** (2,779 / 2,816 / 2,853) | **1,394** (1,407 / 1,394 / 1,347) |
| iCal | 4 | **29.5** (29.5 / 30.0 / 29.3) | **4.7** (4.7 / 4.7 / 4.7) | **905** (913 / 897 / 905) | **810** (810 / 809 / 810) |
| iCal | 1 | **25.6** (25.6 / 25.5 / 25.9) | **4.2** (4.2 / 4.3 / 4.2) | **860** (860 / 860 / 860) | **810** (810 / 810 / 809) |
| php-matcher * | 4 | **130.7** (119.3 / 130.7 / 146.7) | **71.3** (71.3 / 70.2 / 79.6) | **835** (857 / 835 / 827) | **943** (943 / 943 / 934) |
| php-matcher * | 1 | **113.2** (113.2 / 110.8 / 113.4) | **69.9** (69.9 / 81.0 / 64.3) | **738** (734 / 749 / 738) | **542** (535 / 558 / 542) |
| Valinor † | 4 | **832.3** (844.5 / 685.2 / 832.3) | **300.3** (300.3 / 300.3 / 303.3) | **3,500** (3,500 / 3,500 / 3,500) | **1,741** (1,695 / 1,741 / 1,753) |
| libphonenumber † | 4 | **1,239.1** (1,239.1 / 1,393.4 / 1,208.9) | **1,202.5** (1,202.5 / 1,207.8 / 1,194.4) | **3,312** (3,149 / 3,312 / 3,341) | **1,557** (1,557 / 1,574 / 1,426) |

- **The tools do not do the same work.** php-strain does not run the mutants it does not support (column `unsupported`
  above), and that is part of its lead. Infection's time includes its initial coverage run, php-strain's its recording
  run and compiling with an empty cache.
- **Rows with \*** were measured while other containers ran on the same machine, the others with those containers
  stopped (only short-lived ones still ran, during the first Infection run on math; during the rows with †, idle
  databases that took at most 7 % of a core). Load changes the ratio, not only the times: with the containers running, constant_time_encoding with 4
  processes took 88.2 s in Infection and 89.1 s in php-strain. So the rows with \* are less certain. The load of every
  run is in `performance.tsv`.
- **Peak memory** is the cgroup's `memory.peak`. It includes the page cache and cannot exceed the container's limit of
  3500 MiB, which Infection reached in every run on Valinor and in some on libphonenumber; its real need there is not
  known.
- The first attempts on math, Valinor and libphonenumber, with the other containers running, are not in the tables.
  The machine ran out of memory and the kernel killed Infection in 8 of its 10 runs there, with 4 and with 2 processes.
  That says nothing about Infection on a machine with enough memory.
- The validation above used 4 processes, and so does this. 9 processes, as in the measurement of the private project,
  did not fit into the memory. One process was measured on the four small libraries only, because of the time it takes.
- php-strain's totals of killed, escaped, timed out and not covered mutants were those of the table above in every
  run, but for one mutant of Valinor (next section). Infection's differed by a few mutants between runs on Valinor and
  libphonenumber. On libphonenumber it skipped at most 1 mutant for lack of time, not 289 as in the validation, which
  ran under load.

### What the re-run rule changed

The first measurement found php-strain slower on two libraries. Part of the reason: it ran every timed-out mutant that
fits in its limit once more, alone, one after another. Most of them loop endlessly and only waited for their limit
twice. Since `5815335` a mutant that had the processor for (almost) its whole limit is not re-run.

| library, 4 processes | php-strain `9f2683e` | php-strain `5815335` | Infection, both measurements |
|---|---|---|---|
| constant_time_encoding | 66.5 s | 34.7 s | 48.5 s, 48.7 s |
| Valinor | 107.2 s | 92.3 s | 217.4 s, 222.4 s |
| libphonenumber | 392.3 s | 349.5 s | 348.1 s, 345.9 s |

- **One mutant of Valinor changed from `killed` to `timeout`.** It recurses until it runs out of memory: alone after
  1.7 s, beside three other processes not within its limit of 2 s, although it has the processor all the time. Both
  states count as detected, so the scores are the same.
- What still costs time on libphonenumber is deciding every escaped mutant again without the warm-up: 155 s of a
  traced run of 506 s at the older version, on a loaded machine. That corrected 102 states.
- `performance.tsv` also has a measurement of all seven libraries at `9263ceb`, an earlier form of the rule (rows `some`
  in the column of other containers). Other containers took up to 4.5 cores during it, and Infection skipped 268
  mutants of libphonenumber in one run, so it is not used here.
