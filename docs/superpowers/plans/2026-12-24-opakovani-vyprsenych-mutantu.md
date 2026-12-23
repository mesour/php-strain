# Opakování vypršených mutantů – implementační plán

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** O stavu `timeout` rozhoduje běh mutanta o samotě: vypršený mutant, jehož testy se podle záznamu do limitu vejdou, se na konci běhu pustí znovu, sám.

**Architecture:** `MutationPlan::build()` přidá ke každé položce `toRun` zaznamenaný čas. `ForkRunner` po doběhnutí všech mutantů a kontrol pustí po jednom ty vypršené, které mají zaznamenaný čas pod limitem, a ohlásí až výsledek opakování. Nic jiného se v rozvrhu nemění.

**Tech Stack:** PHP ≥ 8.3, `pcntl`, PHPUnit; vše přes `./dev`.

**Spec:** `docs/superpowers/specs/2026-12-24-opakovani-vyprsenych-mutantu-design.md` (závazný).

## Global Constraints

- Všechno běží v Dockeru: `./dev vendor/bin/phpunit`. Celá sada testů projektu musí po každém úkolu projít bez výpisů navíc (teď 268 testů); kvůli testům s časováním ji před posledním commitem pusť dvakrát.
- S `~/maya-projects/klivo-cms` se nepracuje vůbec. Měří se jen na kopii `/private/tmp/claude-501/s/983026788199/scratchpad/klivo-bench/` (`app/`), obraz `strain-bench-pcov-noxdebug`. Když kopie nebo obraz chybí: zastavit a nahlásit. Z kopie se nekopíruje zdrojový kód, jen odkazy soubor:řádek.
- Commity přímo na `main`, anglické zprávy, jeden commit na logický krok. Nepushovat (pushuje řídící relace).
- Nemění se: limity mutantů a strop, rozvrh kontrol (`max(1, jobs − 1)`), `WarmUpPlan`, záznam, číslování mutantů, formát `results.json` a reportu, stavy mutantů, kódy ukončení (0, 1, 2, 3). V `toRun` se stávající klíče (`id`, `timeout`, `classes`) nemění, jen přibude `recorded`.
- Opakuje se nejvýš jednou. Během opakování nežije žádný jiný potomek. Každý mutant je ohlášen (`$onResult`, výsledky) právě jednou, konečným stavem.
- Hlášky anglicky.

## Review Focus

1. Během opakování žije jiný potomek (mutant, kontrola nebo druhé opakování) – nesmí. Test v úkolu 1.
2. Mutant ohlášen dvakrát nebo vůbec (ukazatel průběhu, `results.json`) – právě jednou. Test v úkolu 1.
3. Přerušení (SIGINT/SIGTERM) nebo chyba nástroje během opakování – kód 2, žádný `results.json`, žádné osiřelé procesy. Test v úkolu 1.
4. Mutant s testy delšími než limit se neopakuje (jinak by na skutečném projektu opakování trvalo desítky minut). Test v úkolu 1.
5. Kontrola selže poté, co mutanti doběhli a ve frontě čekají opakování – kód 2, opakování se nespustí. Test v úkolu 1.

---

### Task 1: Opakování v `ForkRunner` a hláška společné kontroly

**Files:**
- Modify: `src/Runtime/MutationPlan.php`, `src/Runtime/ForkRunner.php`, `bin/strain-worker` (jen pokud je potřeba), `bench/same-run.php` (jen pokud by mu nový klíč vadil)
- Create: fixtures pod `tests/fixtures/project/` podle potřeby
- Test: `tests/Runtime/MutationPlanTest.php`, `tests/Runtime/ForkRunnerTest.php`, `tests/Bench/SameRunTest.php` (jen pokud se `same-run.php` mění)

**Interfaces:**
- Produces:
  - Položka `toRun` z `MutationPlan::build()`: `array{id: int, timeout: float, recorded: float, classes: list<array{class: string, tests: list<string>}>}`; `recorded` = sekundy, součet zaznamenaných časů vybraných testů a `overheadMs` jejich tříd (tatáž hodnota, ze které se počítá `timeout`, před násobením a stropem).
  - `ForkRunner::run()` přijímá položky s `recorded` i bez něj; položka bez `recorded` se neopakuje.

**Chování (spec 4.1–4.3):**
- Opakuje se mutant, který skončil `timeout`, má `recorded < timeout` a běh má `--jobs ≥ 2`.
- Takový mutant se po prvním pokusu nehlásí (`$onResult` se nevolá, do výsledků nejde) a zařadí se do fronty opakování.
- Opakování začne, až je fronta mutantů i kontrol prázdná a nežije žádný potomek. Běží vždy jeden; stejný `timeout`, stejná cesta (`spawn`/`child`).
- Stav z opakování je konečný (`killed`, `escaped`, `timeout`, `error`) a teprve ten se ohlásí. Mutant vypršený i podruhé se znovu neřadí.
- Chyba nástroje v dítěti opakování, přerušení a selhání kontroly se chovají jako dnes (výjimka → `finally` zabije potomky → kód 2). Kontroly jsou v tu chvíli už dokončené; kdyby nebyly, opakování nezačne.
- Platí i s `--no-warm`.
- Hláška společné kontroly (id 0), když selhala jen kvůli přeskočeným testům: neradí `--no-warm`. Znění: `With no mutant active, tests that ran in the recording run are skipped when run again after the warm-up (<seznam>). The mutants only they cover would be reported as escaped.` Znění pro skutečná selhání se nemění.

- [ ] **Step 1: `recorded` v plánu.** Test v `MutationPlanTest`: mutant se dvěma testy 300 ms a 200 ms ve třídě s overhead 100 ms → `recorded` 0.6, `timeout` 4.0; mutant se stropem (`maxTimeout` 10, testy 20 s) → `recorded` 20.0, `timeout` 10.0. Ověř selhání, implementuj, ověř průchod. Zkontroluj `bench/same-run.php` a jeho test: nový klíč nesmí změnit jeho verdikt „totožné“ (plány se dál porovnávají podle vybraných testů). Commit.
- [ ] **Step 2: Failing testy opakování v `ForkRunnerTest`** (přes `bin/strain-worker`, jako stávající testy; nové fixtures řiď značkovým souborem, ne časem – vzor `tests-warm-slow-once`, `tests-null-check`):
  - `testMutantTimingOutOnlyOnItsFirstRunGetsTheStateOfItsRerun`: mutovaný kód při prvním spuštění vytvoří značku a zacyklí se, při druhém (značka existuje) doběhne → stav z opakování (`killed` nebo `escaped` podle fixture), ne `timeout`.
  - `testMutantTimingOutAgainStaysTimeoutAndRunsExactlyTwice`: nekonečná smyčka, která při každém spuštění připíše řádek do souboru → `timeout`, právě 2 řádky.
  - `testMutantWhoseTestsAreRecordedLongerThanItsLimitIsNotRerun`: nahrávka upravená tak, že `recorded ≥ timeout` (nebo `--timeout` pod časem testu) → `timeout`, právě 1 spuštění.
  - `testNoOtherChildIsAliveDuringARerun`: stejnou technikou jako `testWithOneJobTheNullMutantRunsAlone` (zámek / čítač) ověř, že při opakování neběží jiný potomek, s `--jobs=3` a aspoň dvěma mutanty k opakování.
  - `testWithOneJobNothingIsRerun`: `--jobs=1` → smyčka běží právě jednou.
  - `testEveryMutantIsReportedExactlyOnce`: počet znaků průběhu na stderr = počet spuštěných mutantů; `results.json` má každého jednou; opakovaný mutant má znak konečného stavu.
  - `testToolFailureInARerunAbortsTheRun`: dítě opakování selže uvnitř nástroje → kód 2, žádný `results.json`.
  - `testCheckFailingWhileRerunsWaitAbortsTheRunWithoutRerunning`: kontrola jednoho testu selže až po doběhnutí mutantů, ve frontě čeká opakování → kód 2, opakovaný mutant běžel právě jednou.
  - `testInterruptDuringARerunLeavesNoChildrenBehind`: SIGTERM pracovnímu procesu během opakování → kód 2, žádný živý potomek (vzor: `testNoMoreChildrenThanJobsAreAliveAndNoneOutliveTheWorker`).
  - `testRerunsHappenWithoutTheWarmUpToo`: `--no-warm` → první test seznamu dává stejný výsledek.
  - `testSharedCheckFailingOnlyOnSkippedTestsDoesNotAdviseNoWarm`: zahřátý test, který se při opětovném spuštění v dítěti přeskočí → kód 2, stderr obsahuje `are skipped when run again after the warm-up` a `reported as escaped`, neobsahuje `--no-warm`.
- [ ] **Step 3: Spusť, ověř, že selhávají ze správného důvodu.**
- [ ] **Step 4: Implementuj.** Stávající testy, které počítaly s jedním spuštěním vypršeného mutanta (`testInfiniteLoopMutantTimesOut`, `testHardDeadlineKillsAChildThatIgnoresTheAlarm` aj.), uprav jen tam, kde se jejich očekávání změnou opravdu mění, a v reportu vyjmenuj které a proč.
- [ ] **Step 5:** `./dev vendor/bin/phpunit` dvakrát → OK, bez výpisů navíc. **Commit** (opakování a hláška zvlášť).

### Task 2: Měření na klivo-cms a dokumentace

**Files:**
- Modify: `README.md`, `docs/benchmarks/2026-12-klivo-cms.md`
- Žádné změny v `src/`, `bin/`, `tests/`.

- [ ] **Step 1: Ověřovací běh:** jen mutační krok s aktuálním kódem nad `baseline-main/unit-1/recording.json` (postup a skripty: `/private/tmp/claude-501/s/983026788199/scratchpad/klivo-bench/task3-checks/drive-mut.sh`). `bench/same-run.php baseline-main/unit-1 <běh>`: body a plán totožné. Každý rozdíl stavu vypiš; očekávaný je jen `852415` (`killed` ve výchozím stavu, sám vyprší 3× ze 3). Rozdíl, kde se mění jiný stav než z/na `timeout`, nebo selhaná kontrola = zastavit a nahlásit.
- [ ] **Step 2: Dva měřené běhy** celé unit sady (9 procesů, `bench/phases.php`, postup jako `task3-checks/drive.sh`), bez vzorkovačů. U každého: kód ukončení, rozpad fází, počet opakovaných mutantů a kolik z nich změnilo stav (zjisti z výstupu nebo dopočítej z `results.json` a plánu; napiš, jak), čas od posledního prvního pokusu do konce (cena opakování; pokud nejde změřit přímo, uveď odhad a označ ho), stavy sledovaných mutantů `852415`, `46202915`, `76349472`, `6619163`, `6619171`, `85917746`. Rozdíly stavů mezi oběma běhy a proti výchozímu stavu vypiš a zařaď; skupina sousedních mutantů se stavem `timeout`, jejíž členové sami doběhnou, je po této změně nález = zastavit a nahlásit.
- [ ] **Step 3: Dokumenty.** Benchmark dokument (česky): nová sekce s výsledky kroků 1–2 vedle běhů z 22. a 23. 12., každé číslo označené (jeden běh / spočteno / odhad); aktualizuj seznam sledovaných mutantů, doporučený `--ignore`, „Pro další plán“ (položka o opakování vyřešena; zůstává otázka mutantů s testy delšími než limit – 208 na klivo-cms, asi 230 s – jako nerozhodnutá). README (anglicky): krátce, že vypršený mutant se na konci pouští znovu sám, kdy ne (`--jobs=1`, testy delší než limit) a co to stojí.
- [ ] **Step 4:** `./dev vendor/bin/phpunit` → OK. **Commit.**
