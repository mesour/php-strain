# Levnější záznam a rychlejší start mutací – implementační plán

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Srazit pevné náklady před prvním mutantem na velké sadě (záznam ≤ 300 s, první výsledek ≤ 30 s od startu fáze mutací na celé unit sadě klivo-cms), aniž se změní stav jediného mutanta.

**Architecture:** Záznamová varianta přestane volat `M::hit()`/`M::probe()` a zapisuje přímo do jednoho statického pole, ve funkcích přes místní referenci. Zahřátí vynechá testy delší než 1 s podle záznamu. Kontrolní potomek bez mutanta běží souběžně s mutanty v jednom z míst `--jobs`.

**Tech Stack:** PHP ≥ 8.3 (CLI, `pcntl`, `posix`), `nikic/php-parser` ^5, PHPUnit 11.5, Docker (`./dev <příkaz>`; na hostiteli PHP není).

**Spec:** `docs/superpowers/specs/2026-12-22-levnejsi-zaznam-a-start-design.md` (závazný); doplňuje `docs/superpowers/specs/2026-12-21-rychle-mutacni-testovani-design.md`.

## Global Constraints

- Všechno běží v Dockeru: `./dev vendor/bin/phpunit`, `./dev composer …`. Celá sada testů projektu musí po každém úkolu projít bez výpisů navíc.
- S `~/maya-projects/klivo-cms` se nepracuje vůbec: nečíst, nespouštět, neměnit. Měří se jen na kopii `/private/tmp/claude-501/s/983026788199/scratchpad/klivo-bench/` (`app/`), obraz `strain-bench-pcov-noxdebug`, postup v `bench/README.md` a `bench/run.sh`. Když kopie nebo obraz chybí: zastavit a nahlásit, nic nenahrazovat. Z kopie se do repozitáře ani do zpráv nekopíruje zdrojový kód, jen odkazy soubor:řádek.
- Commity přímo na `main`, anglické zprávy, jeden commit na logický krok. Nepushovat (pushuje řídící relace).
- Číslování mutantů a sond se nemění. Mutovaná varianta kódu se nemění.
- „Totožný plán“ = stejné zasažené body u každého testu, stejné stavy rozhodnuté předem, stejné testy vybrané pro každého mutanta. Časy se lišit smějí.
- Stavy mutantů: `killed`, `escaped`, `timeout`, `error`, `uncovered`, `unsupported`, `out-of-reach`. Kódy ukončení: 0, 1 (skóre pod minimem), 2 (selhání baseline nebo nástroje), 3 (prostředí).
- Větev `spike/record-cost` je kód na vyhození: smí se číst pro inspiraci, nic se z ní nepřebírá bez testu.

## Review Focus

1. Instrumentovaná funkce, která sama čte své proměnné (`get_defined_vars()`, `compact`, `extract`, `$$x`, `eval`, `include`) – nesmí vidět místní referenci ani se jí nechat ovlivnit. Test v úkolu 3.
2. Generátor nebo rekurze rozpracovaná přes hranici testů – zásah po vyprázdnění pole se musí započítat dalšímu testu. Test v úkolu 2 (vyprázdnění) a 3 (místní forma).
3. Kontrola bez mutanta selže až poté, co mutanti doběhli nebo běží – běh musí skončit kódem 2 bez `results.json` a bez reportu. Test v úkolu 6.
4. Test přeskočený v zahřátí, na kterém závisí jiný test (`@depends`) – závislý test se nesmí v zahřátí spustit a selhat. Test v úkolu 5.
5. `--jobs=1` se souběžnou kontrolou – nesmí vzniknout druhý souběžný proces ani uváznutí. Test v úkolu 6.

---

### Task 1: Výchozí stav, nástroj na srovnání běhů a dvě nevysvětlená pozorování

**Files:**
- Create: `bench/same-run.php`, `tests/Bench/SameRunTest.php`
- Modify: `docs/benchmarks/2026-12-klivo-cms.md` (nový oddíl o obou pozorováních), `bench/README.md` (jak nástroj použít)

**Interfaces:**
- Produces: `php bench/same-run.php <dirA> <dirB> [--ignore=id,id,…]` – oba adresáře obsahují `manifest.json`, `recording.json`, `results.json` jednoho běhu. Vypíše počet rozdílů v (a) zasažených bodech testů, (b) plánu (`MutationPlan::build` nad oběma, `decided` i testy vybrané pro každého mutanta; s `--precise` i bez), (c) stavech mutantů; u nejvýš 20 rozdílů každého druhu vypíše id. Kód 0 = totožné, 1 = rozdíl, 2 = chybí soubor. Sondy se porovnávají jen přes plán.
- Produces: adresáře výchozího stavu (commit `main` před úkolem 2) v `/private/tmp/claude-501/s/983026788199/scratchpad/klivo-bench/baseline-main/automations/` a `…/baseline-main/unit-1/`, `…/unit-2/` (dva běhy celé sady, 9 procesů), každý se třemi soubory výše a s rozpadem časů z `bench/phases.php`.

- [ ] **Step 1:** Test `SameRunTest`: nad dvěma malými ručně složenými adresáři ve `tests/fixtures/bench/` – totožné → kód 0; liší se stav jednoho mutanta → kód 1 a jeho id ve výpisu; s `--ignore=<to id>` → kód 0; jiné pořadí bodů a chybějící nepotřebná sonda → kód 0; chybí `results.json` → kód 2. Spustit, musí selhat.
- [ ] **Step 2:** Napsat `bench/same-run.php`. Spustit test, musí projít.
- [ ] **Step 3:** Pořídit výchozí stav: Automations (1 běh) a celá unit sada (2 běhy, 9 procesů), s uložením tří souborů a rozpadu časů. Ověřit `same-run.php unit-1 unit-2`.
- [ ] **Step 4:** Pozorování 1 (úsek asi 246 s bez výsledků): z `results.json` a `recording.json` určit, kolik mutantů skončilo `timeout`, které testy je pokrývají a jak dlouhé jsou proti stropu 10 s. Potvrdit nebo vyvrátit domněnku „254 × 10 s / 9 procesů“.
- [ ] **Step 5:** Pozorování 2 (2 lišící se stavy mezi běhy): z rozdílu `unit-1` × `unit-2` (a výstupů pokusu, pokud ve složce benchmarku jsou) určit id, mutátor, soubor:řádek a oba stavy. Mutanti na hraně limitu se popíšou. Jiná příčina: místní oprava s testem v tomto úkolu, jinak otevřený nález s reprodukcí. Do zprávy seznam id pro `--ignore`.
- [ ] **Step 6:** Zapsat obojí do dokumentu s benchmarkem (česky), commit.

### Task 2: Jedno pole značek a statická forma

**Files:**
- Modify: `src/Runtime/M.php`, `src/Compiler/SchemataRewriter.php` (`switchExpr`, `switchStmt`, `walkBlock`, `call`), `src/Runtime/RecordRun.php`, `src/Compiler/ProjectCompiler.php` (verze mezipaměti), `bin/strain-worker` pokud bere zásahy sám
- Test: `tests/Runtime/MTest.php`, `tests/Compiler/SchemataRewriterTest.php`, `tests/Runtime/RecordRunTest.php`

**Interfaces:**
- Produces: `M::$r` – veřejná statická vlastnost bez deklarace typu, výchozí `[]`; klíč `N > 0` = zásah mutanta N, klíč `-P` = sonda P.
- Produces: `M::take(): array{hits: list<int>, probes: list<int>}` – vrátí vzestupně seřazené zásahy a sondy (sondy jako kladná čísla) a pole vyprázdní tak, že reference navázané na `M::$r` dřív zůstanou platné. `M::hit()`, `M::probe()`, `M::takeHits()`, `M::takeProbes()` se odstraní.
- Produces: tvary v záznamové variantě (statická forma): výraz `((\Strain\Runtime\M::$r[5] = \Strain\Runtime\M::$r[6] = false) ? null : <původní>)`; příkaz `\Strain\Runtime\M::$r[5] = false;` před původním příkazem; sonda `\Strain\Runtime\M::$r[-P] = true;`.
- Produces: `RecordRun::run()` vrací `outsidePoints` vzestupně seřazené; ostatní tvar beze změny.

- [ ] **Step 1:** `MTest`: `take()` vrací seřazené zásahy a sondy a vyprázdní pole; reference `$x = &M::$r` vzatá před `take()` po něm dál zapisuje do pole, které uvidí další `take()`. Musí selhat.
- [ ] **Step 2:** Upravit `M`. Test projde.
- [ ] **Step 3:** `SchemataRewriterTest`: záznamová varianta vzorových souborů neobsahuje `M::hit(` ani `M::probe(`; po provedení vzorové funkce vrátí `M::take()` stejné zásahy a sondy jako dnešní forma (očekávané hodnoty vzít z dnešních testů). Stávající harness ekvivalence musí projít beze změny očekávání. Musí selhat.
- [ ] **Step 4:** Upravit rewriter, `RecordRun` (včetně řazení `outsidePoints`) a zvýšit verzi mezipaměti. Přepsat testy, které volaly staré metody.
- [ ] **Step 5:** Celá sada `./dev vendor/bin/phpunit`, commit.

### Task 3: Místní forma značek

**Files:**
- Modify: `src/Compiler/SchemataRewriter.php`
- Test: `tests/Compiler/SchemataRewriterTest.php`, nové vzorové soubory v `tests/fixtures/rewriter/`

**Interfaces:**
- Consumes: `M::$r`, tvary z úkolu 2.
- Produces: funkce, metoda a uzávěr (`function`) s místní formou mají jako první příkaz těla `$__strain = &\Strain\Runtime\M::$r;` a značky `$__strain[N] = false` / `$__strain[-P] = true`. Řádkování variant se nemění (příkaz stojí na řádku úvodní závorky těla).
- Statická forma zůstává pro: šipkové funkce; kód mimo funkce; tělo s nejvýš jednou značkou (zásahy a sondy dohromady, bez vnořených uzávěrů, šipkových funkcí a anonymních tříd); tělo, které ve vlastním kódu včetně vnořených šipkových funkcí, ale bez vnořených uzávěrů a tříd obsahuje volání `get_defined_vars`, `compact`, `extract`, `eval`, `include`/`require`(`_once`), proměnnou proměnné (`$$x`, `${…}`) nebo proměnnou `$__strain`.

- [ ] **Step 1:** Testy, každý nejdřív selže:
  - funkce se dvěma značkami má úvodní příkaz a místní značky; funkce s jednou značkou, šipková funkce a kód mimo funkce mají statické;
  - po jednom případu na každou zakázanou konstrukci → statická forma; táž konstrukce jen ve vnořeném uzávěru → vnější funkce má místní formu;
  - `get_defined_vars()` v instrumentované funkci vrací přesně totéž co v původní;
  - generátor: první `yield` v jednom „testu“, `M::take()`, pokračování → zásah z pokračování je v dalším `take()`; totéž pro rekurzi rozpracovanou přes `take()` (zpětné volání uprostřed);
  - metoda, statická metoda, uzávěr s `use`, funkce s parametrem předaným referencí, konstruktor s povýšenými parametry: harness ekvivalence (hodnoty, výjimky, varování) projde;
  - čísla řádků ve variantě odpovídají originálu (stávající test rozšířit o funkci s místní formou).
- [ ] **Step 2:** Implementovat. Testy projdou.
- [ ] **Step 3:** Celá sada, commit.

### Task 4: Jen potřebné sondy

**Files:**
- Modify: `src/Compiler/SchemataRewriter.php`
- Test: `tests/Compiler/SchemataRewriterTest.php`

**Interfaces:**
- Produces: záznamová varianta obsahuje jen sondy, jejichž číslo je `MutantRecord::$probe` některého mutanta souboru. Čísla sond v `MutantRecord` se nemění. Pravidlo „nejvýš jedna značka“ z úkolu 3 počítá skutečně vypsané značky.

- [ ] **Step 1:** Test: soubor s příkazy bez mutantů i s mutanty – ve variantě jsou právě sondy odkazované mutanty; `MutantRecord::$probe` každého mutanta je stejné jako před změnou (hodnoty z dnešního výstupu); soubor bez mutantů nemá žádnou sondu. Musí selhat.
- [ ] **Step 2:** Implementovat.
- [ ] **Step 3:** Změřit kompilaci celého `src` kopie klivo-cms před změnou (commit úkolu 3) a po ní, 3 běhy každá, mediány do zprávy. Když změna přidá víc než 5 s, přepracovat bez druhého průchodu a změřit znovu.
- [ ] **Step 4:** Celá sada, commit.

### Task 5: Zahřátí bez pomalých testů

**Files:**
- Create: `src/Runtime/WarmUpPlan.php`, `tests/Runtime/WarmUpPlanTest.php`
- Modify: `src/Runtime/ForkRunner.php` (`__construct`, `warmUp`), `bin/strain-worker`
- Test: `tests/Runtime/ForkRunnerTest.php`, případně nový fixture projekt ve `tests/fixtures/project/`

**Interfaces:**
- Consumes: záznam `array{tests: array<string, array{class, ms, points, probes, depends}>, classes: array<string, array{overheadMs: float}>, outsidePoints}`; `PhpUnitAdapter::runClass(string $class, ?array $only, callable $onStart, callable $onEnd): bool` (prázdné `$only` nespustí nic, ani třídní hooky).
- Produces: `WarmUpPlan::MAX_TEST_SECONDS = 1.0`; `WarmUpPlan::select(array $recording, float $maxTestSeconds = self::MAX_TEST_SECONDS): array<string, list<string>>` – třída → testy, které zahřátí spustí. Vynechá test s `ms` nad prahem, test závislý (i nepřímo) na vynechaném a všechny testy třídy s `overheadMs` nad prahem; třídy bez zbylých testů ve výsledku nejsou.
- Produces: `new ForkRunner(PhpUnitAdapter $adapter, int $jobs, bool $warm, ?array $warmUpTests = null)`; `null` = zahřát všechno jako dnes.
- Produces: `strain-worker mutate … [--warm-max-test=S]` (kladné číslo, výchozí `WarmUpPlan::MAX_TEST_SECONDS`); worker předá `WarmUpPlan::select(...)` do `ForkRunner`. `bin/strain` novou volbu nemá.

- [ ] **Step 1:** `WarmUpPlanTest`: test nad prahem vynechán; přesně na prahu ponechán; závislý a nepřímo závislý test vynechán; třída s režií nad prahem vynechána celá; třída, které nezbyl žádný test, ve výsledku není. Musí selhat.
- [ ] **Step 2:** Implementovat `WarmUpPlan`.
- [ ] **Step 3:** `ForkRunnerTest` (úroveň workeru, fixture s jedním testem, který spí déle než zadaný práh, a s testem na něm závislým): s `--warm-max-test` pod délkou testu se v zahřátí pomalý ani závislý test nespustí (ověřit vedlejším efektem, např. souborem, který test zapisuje), výsledné stavy mutantů jsou stejné jako bez volby; test selhávající až při druhém spuštění, který zahřátí přeskočilo, projde kontrolou bez mutanta (poprvé běží až v ní). Musí selhat.
- [ ] **Step 4:** Implementovat v `ForkRunner` a workeru.
- [ ] **Step 5:** Celá sada, commit.

### Task 6: Kontrola bez mutanta souběžně s mutanty

**Files:**
- Modify: `src/Runtime/ForkRunner.php` (`run`, `runNullMutant`, `reap`), `src/Runtime/WarmUpPlan.php`, `bin/strain-worker`
- Test: `tests/Runtime/ForkRunnerTest.php`, `tests/Runtime/WarmUpPlanTest.php`, `tests/Cli/RunCommandTest.php`

**Interfaces:**
- Produces: `WarmUpPlan::nullMutantTimeout(array $recording, array $toRun): float` = 10 × (součet `ms` testů, které plán vybírá, + součet `overheadMs` jejich tříd) / 1000 + 60.0.
- Produces: `new ForkRunner($adapter, $jobs, $warm, $warmUpTests = null, ?float $nullMutantTimeout = null)`; `null` = dnešní výpočet z délky zahřátí.
- Chování: s `$warm` se potomek s id 0 spustí první a zabere jedno místo z `$jobs`; ostatní místa hned spouštějí mutanty. Při `$jobs === 1` běží kontrola napřed sama. `run()` se nevrátí, dokud kontrola neskončí. Selhání kontroly (testy selhaly, limit vypršel, proces skončil bez verdiktu) ukončí ostatní potomky a vyhodí stejnou `RuntimeException` jako dnes; `$onResult` se pro id 0 nevolá a id 0 není ve vráceném poli.

- [ ] **Step 1:** Testy, každý nejdřív selže:
  - `nullMutantTimeout` vrací hodnotu podle vzorce pro ručně složený záznam a plán;
  - s `--jobs=2` a pomalou kontrolou (fixture: test, který s `M::$id === 0` spí) doběhne první mutant dřív než kontrola (pořadí z průběhového výpisu nebo časových značek);
  - kontrola selže poté, co už mutanti doběhli → kód 2, hláška se jmény testů, žádný `results.json`;
  - vypršení limitu kontroly → kód 2, žádný `results.json`;
  - `--jobs=1`: v žádném okamžiku neběží dva potomci (ověřit např. zámkem v souboru, který testy fixture berou) a běh doběhne;
  - `RunCommandTest`: při selhání kontroly `bin/strain` nevypíše souhrn ani nezapíše JSON report a skončí kódem 2;
  - stávající testy `--no-warm` a `--check-warm` projdou beze změny.
- [ ] **Step 2:** Implementovat.
- [ ] **Step 3:** Celá sada, commit.

### Task 7: Měření a dokumentace

**Files:**
- Modify: `docs/benchmarks/2026-12-klivo-cms.md`, `bench/README.md` pokud se změnil postup

**Interfaces:**
- Consumes: `bench/same-run.php`, výchozí stav a seznam `--ignore` z úkolu 1, `bench/run.sh`, `bench/phases.php`, `bench/compare.php`.

- [ ] **Step 1:** Automations: jeden běh uložit; `same-run.php baseline-main/automations <nový>` → kód 0. `--check-warm` → 0 rozdílů. Srovnání s Infection přes `bench/compare.php` → shoda stavů 100 %.
- [ ] **Step 2:** Celá unit sada, 9 procesů, dva běhy s rozpadem fází; `same-run.php baseline-main/unit-1 <nový> --ignore=<id z úkolu 1>` → kód 0 pro oba běhy. Každý jiný rozdíl se nahlásí s id a měření se zastaví.
- [ ] **Step 3:** Ověřit cíle: záznam ≤ 300 s; start fáze mutací → první výsledek ≤ 30 s. Nesplněný cíl se nahlásí s čísly, neupravuje se práh ani návrh.
- [ ] **Step 4:** Přeměřit hlavní čísla Automations (mediány tří běhů, 1 a 9 procesů, oba nástroje prokládaně, stejné nastavení Infection jako u posledního řádku). Dosavadní řádek ponechat jako označený starší.
- [ ] **Step 5:** Zapsat do dokumentu (česky): nový rozpad fází vedle starého, celkový čas, co se změnilo a proč, seznam pro další plán (záznam ve více procesech, pamatování záznamu, mutovaná varianta 1,8× čistého kódu, mutanti čekající na strop limitu). Commit.
