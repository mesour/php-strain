# Kontrola testů vynechaných ze zahřátí – implementační plán

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Test vynechaný ze zahřátí, který bez aktivního mutanta sám neprojde, ukončí běh kódem 2 se jménem testu, místo aby tiše rozhodl o mutantech.

**Architecture:** `WarmUpPlan::checks()` sestaví z nahrávky a plánu seznam kontrol: jednu pro testy, které zahřátí pustilo (id 0, dnešní „null mutant“), a jednu pro každý vynechaný vybraný test (záporná id). `ForkRunner` je pouští před mutanty ve slotech `--jobs`, jeden slot nechává mutantům, a první neúspěšná kontrola běh ukončí dnešní cestou (RuntimeException → kód 2).

**Tech Stack:** PHP ≥ 8.3, `pcntl`, PHPUnit; vše přes `./dev`.

**Spec:** `docs/superpowers/specs/2026-12-23-kontrola-vynechanych-testu-design.md` (závazný). Souvislosti: `docs/superpowers/specs/2026-12-22-levnejsi-zaznam-a-start-design.md` kap. 5.2, 5.3.

## Global Constraints

- Všechno běží v Dockeru: `./dev vendor/bin/phpunit`. Celá sada testů projektu musí po každém úkolu projít bez výpisů navíc (teď 244 testů).
- S `~/maya-projects/klivo-cms` se nepracuje vůbec. Měří se jen na kopii `/private/tmp/claude-501/s/983026788199/scratchpad/klivo-bench/` (`app/`), obraz `strain-bench-pcov-noxdebug`, postup v `bench/README.md`. Když kopie nebo obraz chybí: zastavit a nahlásit. Z kopie se nekopíruje zdrojový kód, jen odkazy soubor:řádek.
- Commity přímo na `main`, anglické zprávy, jeden commit na logický krok. Nepushovat (pushuje řídící relace).
- Nemění se: `--no-warm` (žádné kontroly), práh `WarmUpPlan::MAX_TEST_SECONDS = 1.0`, `WarmUpPlan::select()`, číslování mutantů, záznam, `MutationPlan::build()` navenek (stejný výstup pro stejný vstup), stavy mutantů a kódy ukončení (0, 1, 2, 3).
- Selhání, vypršení nebo chybějící výsledek kterékoli kontroly: kód 2, žádný `results.json`, žádný report, žádné osiřelé procesy.
- Hlášky anglicky. Hláška kontroly jednotlivého testu neradí `--no-warm`.

## Review Focus

1. `--jobs=1` s několika kontrolami – běží po jedné, mutanti až po nich, žádný druhý souběžný proces, žádné uváznutí. Test v úkolu 2.
2. Kontrola selže nebo vyprší až poté, co všichni mutanti doběhli – kód 2, žádný `results.json`. Test v úkolu 2.
3. Vynechaný test, který je ve výběru jen jako závislost jiného testu – má vlastní kontrolu. Test v úkolu 1.
4. Závislost v jiné třídě – kontrola pouští obě třídy stejně jako mutant. Test v úkolu 1.
5. Žádný vybraný test nebyl zahřátý (všechny vynechané) – kontrola s id 0 nevznikne a běh přesto neskončí bez dokončených kontrol; a naopak nic vynechaného – chování jako dnes. Testy v úkolech 1 a 2.

---

### Task 1: `WarmUpPlan::checks()`

**Files:**
- Modify: `src/Runtime/WarmUpPlan.php`, `src/Runtime/MutationPlan.php`
- Test: `tests/Runtime/WarmUpPlanTest.php`, `tests/Runtime/MutationPlanTest.php`

**Interfaces:**
- Consumes: `WarmUpPlan::select()` (výstup `array<string, list<string>>` třída => testy zahřátí), `$toRun` z `MutationPlan::build()`.
- Produces:
  - `MutationPlan::classesFor(list<string> $testIds, array $recording): array{classes: list<array{class: string, tests: list<string>}>, ms: float}` – veřejná statická; pro dané testy přidá jejich zaznamenané závislosti (jen ty, které v nahrávce jsou), seřadí podle pořadí nahrávky, seskupí po třídách, třídy seřadí podle součtu časů (stabilně) – přesně jak to dnes dělá `build()` pro jednoho mutanta; `ms` = součet časů testů + `overheadMs` každé třídy. `build()` ji používá, logika není ve dvou kopiích.
  - `WarmUpPlan::checks(array $recording, array $toRun, array $warmUpTests): list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>, alone: ?string}>`
    - „vybraný test“ = test, který je v `classes[].tests` aspoň jednoho prvku `$toRun`.
    - Prvek s `id` 0 a `alone` null: všechny vybrané testy, které jsou ve `$warmUpTests`; třídy a testy v pořadí prvního výskytu v `$toRun` (jako dnešní `ForkRunner::nullMutant()`). Když žádný není, prvek chybí. Je první.
    - Pro každý vybraný test mimo `$warmUpTests` jeden prvek: `alone` = id testu, `classes` = `MutationPlan::classesFor([$test], $recording)['classes']`.
    - `timeout` každého prvku = `10 * ms / 1000 + 60.0`, kde `ms` je součet časů jeho testů a `overheadMs` jeho tříd.
    - Prvky jednotlivých testů jsou seřazené od nejdelšího `timeout` (při shodě pořadí nahrávky) a mají id −1, −2, … v tomto pořadí.
  - `WarmUpPlan::nullMutantTimeout()` se odstraní (nahrazuje ji `checks()`); volání v `bin/strain-worker` upraví úkol 2 – do té doby ho nech fungovat nejmenší možnou změnou (např. ponech metodu do úkolu 2 a smaž ji tam). Rozhodni podle toho, co nechá sadu zelenou; úkol 2 ji smaže.

- [ ] **Step 1: Testy `classesFor`** v `MutationPlanTest`: (a) test bez závislostí → jedna třída, jeden test, `ms` = čas + overhead; (b) test se závislostí v téže třídě → `[závislost, test]` v pořadí nahrávky; (c) závislost v jiné třídě → dvě třídy, seřazené podle součtu časů; (d) závislost, která v nahrávce není, se vynechá; (e) existující testy `build()` dál procházejí beze změny očekávání.
- [ ] **Step 2: Spusť, ověř selhání** (`./dev vendor/bin/phpunit --filter MutationPlanTest`), pak vytáhni logiku z `build()` do `classesFor()` a ověř, že prochází.
- [ ] **Step 3: Testy `checks`** v `WarmUpPlanTest`, s přesnými hodnotami:
  - nic vynechaného → právě jeden prvek, `id` 0, `alone` null, timeout `10 × (Σ ms + Σ overhead)/1000 + 60`;
  - vybraný vynechaný test `S` (1500 ms, třída s overhead 100 ms) → prvek `id` −1, `alone` `S`, `classes` `[{class, tests: [S]}]`, `timeout` 76.0; prvek 0 neobsahuje `S`;
  - všechny vybrané testy vynechané → žádný prvek s `id` 0;
  - vynechaný test vybraný jen jako závislost jiného testu → má vlastní prvek;
  - vynechaný závislý test se závislostí v jiné třídě → jeho prvek má obě třídy;
  - test vynechaný, ale žádným mutantem nevybraný → žádný prvek;
  - dva vynechané testy s časy 2 s a 5 s → pořadí id −1 (5 s), −2 (2 s);
  - prázdné `$toRun` → `[]`.
- [ ] **Step 4: Spusť, ověř selhání, implementuj, ověř průchod.**
- [ ] **Step 5: Celá sada** `./dev vendor/bin/phpunit` → OK, bez výpisů navíc. **Commit.**

### Task 2: `ForkRunner` pouští kontroly

**Files:**
- Modify: `src/Runtime/ForkRunner.php`, `bin/strain-worker`, `src/Runtime/WarmUpPlan.php` (smazání `nullMutantTimeout`, pokud zbyla)
- Create: fixture `tests/fixtures/project/phpunit.order-dependent.xml` + `tests/fixtures/project/tests-order-dependent/`, `phpunit.order-declared.xml` + `tests-order-declared/`
- Test: `tests/Runtime/ForkRunnerTest.php` (a `tests/Cli/…` test `RunCommand`, pokud existující test selhané kontroly potřebuje úpravu)

**Interfaces:**
- Consumes: `WarmUpPlan::checks()` z úkolu 1.
- Produces:
  - `new ForkRunner(PhpUnitAdapter $adapter, int $jobs, bool $warm, ?array $warmUpTests = null, ?array $checks = null)` – pátý parametr nahrazuje `$nullMutantTimeout`. `$checks === null` (jen přímé použití v testech) = jedna kontrola id 0 se všemi vybranými testy a limitem `5 × zahřátí + 1 s`, jako dnes.
  - `bin/strain-worker mutate`: staví `$warmUpTests = WarmUpPlan::select(...)` a `$checks = WarmUpPlan::checks($recording, $plan['toRun'], $warmUpTests)`; testovací volba `--null-timeout=S` přepíše `timeout` každé kontroly.

**Chování (spec 4.1–4.5):**
- S `$warm === false` se nepouští žádná kontrola.
- Kontroly čekají ve frontě před mutanty. Najednou běží nejvýš `max(1, $jobs − 1)` kontrol; mutanti berou jen sloty, které po kontrolách zbudou a které fronta kontrol právě nemůže využít. Důsledek: při `--jobs=1` běží kontroly po jedné a mutanti až po poslední; při `--jobs ≥ 2` má mutant vždy aspoň jeden slot.
- Dítě kontroly má `M::$id = 0`, pouští všechny své testy a jmenuje všechna selhání (jako dnešní id 0).
- Kontrola skončí jinak než `escaped` → `RuntimeException`, `finally` zabije ostatní procesy (dnešní cesta). Běh se nevrátí úspěšně, dokud je nějaká kontrola ve frontě nebo živá; stávající pojistka „ended without a result“ platí pro všechny kontroly.
- Hlášky:
  - id 0: dnešní znění `afterWarmUp(...)` včetně rady `--no-warm`.
  - kontrola jednoho testu (`alone` = T), selhání testů: `Test T passed in the recording run but fails with no mutant active when run on its own, as the mutants run it (<seznam selhání>). It most likely depends on another test without declaring it: declare the dependency with #[Depends]. Otherwise it would decide every mutant it covers.`
  - kontrola jednoho testu, vypršení / konec procesu / bez verdiktu: stejný začátek `Test T passed in the recording run but did not pass with no mutant active when run on its own (<důvod jako dnes: they did not finish within %.1f s | the process ended while they ran | the child ended without a verdict>).` + věta `Otherwise…` se nahradí `That would decide every mutant it covers.`
- Úklid: rozdělení selhání na „zahřáté / vynechané“ uvnitř dítěte id 0 a v `checkNullMutant` (`warmedUp()`, `leavesOutAnyOf()`, zpráva „where the warm-up did not run them“) se odstraní – vynechané testy v id 0 už neběží. Docblocky třídy a metod popíšou nový stav.
- Hláška nástroje `The tool failed while running the tests with no mutant active` platí pro každé id ≤ 0.

- [ ] **Step 1: Fixtures.** `tests-order-dependent`: jedna třída, dva testy, každý ≥ 250 ms (`usleep`), druhý projde jen když první ve stejném procesu nastavil statickou proměnnou; bez `#[Depends]`; oba volají `Calc::max` tak, aby mutant `>` → `>=` nešel zabít (vzor: reprodukce v `/private/tmp/claude-501/s/983026788199/scratchpad/final-review/order.sh`, `project/`). `tests-order-declared`: totéž s `#[Depends('…')]` na druhém testu. Testy se pouštějí s `--warm-max-test=0.2`.
- [ ] **Step 2: Failing testy v `ForkRunnerTest`:**
  - `testLeftOutTestFailingOnItsOwnAbortsTheRunAndNamesIt` (order-dependent): kód 2; stderr obsahuje id druhého testu, `when run on its own` a `#[Depends]`; neobsahuje `--no-warm`; `results.json` neexistuje.
  - `testLeftOutTestWithADeclaredDependencyPassesItsCheck` (order-declared): kód 0; mutant `>` → `>=` má stav `escaped`.
  - `testLeftOutTestPassingOnItsOwnGivesTheSameStatesAsWhenWarmed`: existující fixture `phpunit.warm-slow.xml` s `--warm-max-test` pod a nad časem pomalého testu → totožné `results.json`.
  - `testWithOneJobTheChecksRunOneAtATimeBeforeTheMutants`: aspoň dvě kontroly, `--jobs=1`; stejnou technikou jako stávající `testWithOneJobTheNullMutantRunsAlone` ověř, že nikdy neběží dva procesy naráz a že první mutant začne až po poslední kontrole.
  - `testWithSeveralJobsOneSlotStaysForTheMutants`: počet kontrol ≥ `--jobs`, mutant dokončí dřív, než skončí pomalé kontroly.
  - `testCheckFailingAfterTheMutantsFinishedAbortsTheRun`: kontrola jednoho testu selže až po doběhnutí mutantů → kód 2, žádný `results.json`.
  - `testCheckRunningOutOfTimeAbortsTheRun`: `--jobs=3 --null-timeout=…` tak, aby vypršela kontrola jednoho testu; stderr obsahuje id testu a `did not finish within`.
  - `testWithNoWarmedTestSelectedOnlyTheSingleTestChecksRun`: `--warm-max-test=0` (vše vynecháno) na malé sadě → běh projde, stavy stejné jako běžně.
  - Uprav stávající testy, které připínaly odstraněné znění (`testLeftOutTestFailingWithNoMutantIsNotBlamedOnTheWarmUp`, `testSlowTestFailingOnlyWhenRunAgainPassesTheNullMutantWhenNotWarmed` aj.), na nové chování; žádný se nemaže bez náhrady, která hlídá totéž riziko.
- [ ] **Step 3: Spusť, ověř, že nové testy selhávají ze správného důvodu.**
- [ ] **Step 4: Implementuj** v `ForkRunner` a `bin/strain-worker`; smaž `WarmUpPlan::nullMutantTimeout()`.
- [ ] **Step 5:** `./dev vendor/bin/phpunit` → OK, bez výpisů navíc; spusť celou sadu dvakrát (testy s časováním). **Commit.**

### Task 3: Dokumentace a měření na klivo-cms

**Files:**
- Modify: `README.md` (sekce „Known limitations“), `docs/benchmarks/2026-12-klivo-cms.md`, `docs/superpowers/specs/2026-12-22-levnejsi-zaznam-a-start-design.md` (poznámka v kap. 5.2)
- Žádné změny v `src/`, `bin/`, `tests/`.

- [ ] **Step 1: Ověřovací běh celé unit sady (9 procesů) se stejnými limity:** po záznamu nahraď časy nahrávky výchozími (`bench/patch-times.php <nový recording.json> baseline-main/unit-1/recording.json`), pak mutační krok; `bench/same-run.php baseline-main/unit-1 <běh>` musí hlásit totožné (bez `--ignore`, jako minule). Rozdíl = zastavit a nahlásit, nic neupravovat.
- [ ] **Step 2: Jeden měřený běh** se skutečnými časy a rozpadem fází (`bench/phases.php`), stejně jako běhy v `task7/` (skripty `drive.sh` tamtéž). Každý rozdíl stavu proti výchozímu stavu vypiš a zařaď (hrana limitu / nevysvětlený; nevysvětlený = zastavit). Zaznamenej: počet kontrol, které běžely, a že běh skončil kódem 0.
- [ ] **Step 3: Vyhodnoť** proti měřeným běhům z 22. 12. (837 / 849 s celkem, 11,6 / 11,9 s do prvního výsledku, zbytek 529,7 / 530,3 s): první výsledek ≤ 30 s je cíl; celkový čas jen uveď, s poctivým označením (jeden běh, žádný medián).
- [ ] **Step 4: Dokumenty (česky; README anglicky jako dosud):**
  - README: „Known limitations“ – odstavec o nedeklarované závislosti nahraď popisem kontroly (co se stane, co s tím); doplň větu, že s `--no-warm` se neověřuje nic a nedeklarovaná závislost tam může dát špatné stavy.
  - benchmark dokument: nová krátká sekce s výsledkem kroků 1–3; položku o omezení v „Pro další plán“ a poznámky u `--check-warm` a u „kontrola po zahřátí“ uprav podle nového stavu.
  - spec z 22. 12., kap. 5.2: k poznámce „Zjištění závěrečné kontroly“ dopiš datovaný odkaz na nový návrh a že je opraveno.
- [ ] **Step 5:** `./dev vendor/bin/phpunit` → OK. **Commit.**
