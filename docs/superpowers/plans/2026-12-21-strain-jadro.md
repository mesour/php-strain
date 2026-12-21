# Strain – jádro (plán 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Nástroj pro mutační testování PHP, který na unit testech dá stejné výsledky jako Infection aspoň 8× rychleji, protože mutanty přepíná uvnitř jednoho zahřátého procesu a pro každého jen forkne.

**Architecture:** Tři části s oddělenými závislostmi. Překladač (vlastní proces, php-parser + mutátory Infection) přepíše zdrojáky do dvou variant s přepínači a zapíše manifest. Běhová část bez závislostí se načte do procesu s testy projektu: podstrčí přepsané soubory, zaznamená pokrytí a forkuje potomky. Řídicí část čte `infection.json5`, pouští obojí a píše reporty.

**Tech Stack:** PHP 8.2+ (CLI, `pcntl`, `posix`), `nikic/php-parser` ^5, `infection/infection` připnutá na 0.35.16 jako knihovna, PHPUnit 11 (jak pro vlastní testy, tak jako cílový framework), Docker pro vývoj a benchmark.

**Spec:** `docs/superpowers/specs/2026-12-21-rychle-mutacni-testovani-design.md`

**Rozsah:** Spec je větší než jeden plán. Tenhle plán dodá fungující nástroj od konfigurace po report, změřený proti Infection. Plán 2 (samostatný, později) přidá: zbylé přepínače a reporty (`--git-diff-*`, textový log, Stryker JSON a HTML, anotace GitHub), háčky kolem forku pro testy s databází, PHPUnit 12, testy v odděleném procesu a dotažení mutátorů, které tady vyjdou jako nepodporované.

## Global Constraints

- Repozitář: `/Users/maya/maya-system/php-strain`. Zatím není git; Task 1 dělá `git init`.
- Na hostu není PHP. Každý příkaz jde přes `./dev <příkaz>` (Task 1), který ho pustí v kontejneru.
- Jmenný prostor `Strain\`. Běhová část je `Strain\Runtime\` a nesmí použít nic mimo PHP, `pcntl`, `posix` a PHPUnit projektu. Nenačítá se přes Composer, ale přes `src/Runtime/autoload.php` (ruční `require` seznam).
- Přepínací třída je `\Strain\Runtime\M`. V přepsaném kódu se vždy píše plně kvalifikovaně.
- PHP 8.2 a novější, Linux a macOS. PHPUnit cílového projektu 11.x.
- Nástroj nikdy nezapisuje do cílového projektu. Vše jde do cache složky (výchozí `sys_get_temp_dir()/strain/<sha1 cesty projektu>`, přepsatelné `tmpDir` z konfigurace).
- Infection se volá jen z `src/Compiler/InfectionMutations.php`. Žádný jiný soubor nesmí zmínit `Infection\`.
- Stavy mutanta (řetězce v manifestu, výsledcích i reportech): `killed`, `escaped`, `timeout`, `error`, `uncovered`, `unsupported`, `out-of-reach`.
- Výchozí počítání je srovnávací (po řádcích jako Infection), přesné je za `--precise`.
- Commit po každém tasku, zprávy ve tvaru `feat: …` / `test: …` / `chore: …`.

## Review Focus

1. **Zdroják, který nejde přeložit nebo po přepsání zkompilovat.** Nástroj soubor nechá v původní podobě, jeho mutanty označí `unsupported` s důvodem a běží dál. (Task 3)
2. **Chybí `pcntl` nebo `posix`.** Nástroj skončí před jakoukoli prací kódem 3 a zprávou, která rozšíření jmenuje a říká, jak ho v Docker image doplnit. (Task 9)
3. **Kód nebo test v potomkovi volá `exit`, tiskne na výstup nebo nechá otevřený výstupní buffer.** Výsledek mutanta je `killed` (u `exit`) a výstup nástroje zůstane čistý. (Task 8)
4. **Projekt čte vlastní zdrojáky jako data** (`file_get_contents`, `highlight_file`, `token_get_all` nad `__FILE__`). Dostane původní obsah, přepsaný jde jen do `include`/`require`. (Task 4)
5. **Výchozí testy neprojdou, nebo žádný test nepokrývá žádného mutanta.** V prvním případě kód 2 a jména padajících testů, ve druhém report s nulami bez dělení nulou. (Task 6, Task 9)

---

## Struktura souborů

```
dev                               obal: docker run nad vývojovým image
docker/Dockerfile                 php:8.4-cli + pcntl + composer + git
composer.json
bin/strain                      řídicí část
bin/strain-compile              překladač (vlastní proces, Composer autoload nástroje)
bin/strain-worker               běhová část (autoload projektu + src/Runtime/autoload.php)
src/Compiler/MutationSite.php     jedno místo a jeho mutovaný uzel
src/Compiler/InfectionMutations.php   adaptér na Infection
src/Compiler/SchemataRewriter.php     AST -> dvě varianty s přepínači
src/Compiler/RewriteResult.php
src/Compiler/MutantRecord.php
src/Compiler/SlotRegistry.php     stabilní čísla souborů
src/Compiler/ProjectCompiler.php  soubory, cache, manifest
src/Runtime/autoload.php
src/Runtime/M.php                 přepínač a záznam
src/Runtime/SourceInterceptor.php podstrčení souborů při include
src/Runtime/PhpUnitAdapter.php    sestavení a běh testů uvnitř procesu
src/Runtime/Outcome.php
src/Runtime/RecordRun.php
src/Runtime/MutationPlan.php      čistá funkce: manifest + záznam -> co pustit
src/Runtime/ForkRunner.php
src/Config/InfectionConfig.php
src/Report/Scores.php
src/Report/ConsoleReport.php
src/Report/InfectionJsonReport.php
src/Cli/RunCommand.php
tests/…                           zrcadlí src/
tests/fixtures/project/           malý projekt s PHPUnit pro testy běhové části
bench/Dockerfile, bench/run.sh, bench/compare.php
```

Formáty souborů v cache (všechny JSON):

- `manifest.json`: `{"files": {"<abs. cesta zdrojáku>": {"record": "<cesta>", "mutate": "<cesta>"}}, "mutants": [MutantRecord…]}`
- `recording.json`: `{"tests": {"<testId>": {"class": "<třída>", "ms": 1.2, "points": [id…], "probes": [id…], "depends": ["<testId>"…]}}, "outsidePoints": [id…]}`
- `results.json`: `{"<id mutanta>": "<stav>"}`

`testId` je `Třída::metoda` a u data provideru `Třída::metoda with data set …`, přesně jak vrací `TestCase::nameWithDataSet()`.

Číslo mutanta i sondy je `slot souboru * 65536 + pořadí v souboru`.

---

### Task 1: Základ repozitáře a mutátory Infection jako knihovna

**Files:**
- Create: `dev`, `docker/Dockerfile`, `composer.json`, `phpunit.xml`, `.gitignore`
- Create: `src/Compiler/MutationSite.php`, `src/Compiler/InfectionMutations.php`
- Test: `tests/Compiler/InfectionMutationsTest.php`

**Interfaces:**
- Produces:
  ```php
  final class MutationSite {
      /** @param \PhpParser\Node|list<\PhpParser\Node> $mutated */
      public function __construct(
          public readonly string $mutatorName,   // např. "GreaterThan"
          public readonly string $nodeClass,     // třída původního uzlu
          public readonly int $startPos, public readonly int $endPos,   // startFilePos / endFilePos
          public readonly int $startLine,
          public readonly \PhpParser\Node|array $mutated,
      ) {}
  }
  final class InfectionMutations {
      /** @param array<string,mixed> $mutatorSettings obsah klíče "mutators" z infection.json5 */
      public function __construct(array $mutatorSettings);
      /** @return list<MutationSite> v pořadí, v jakém je vydá Infection */
      public function forFile(string $absPath, string $code): array;
  }
  ```

- [ ] **Step 1:** `git init`. Napiš `docker/Dockerfile` (`FROM php:8.4-cli`, `docker-php-ext-install pcntl`, Composer, git, unzip) a `dev` (sestaví image `strain-dev`, když chybí, a pustí `docker run --rm -v "$PWD":/app -w /app strain-dev "$@"`). Ověř: `./dev php -m | grep -E 'pcntl|posix'` vypíše oba.
- [ ] **Step 2:** `composer.json`: `php: >=8.2`, `nikic/php-parser: ^5.7`, `infection/infection: 0.35.16` (přesná verze), dev `phpunit/phpunit: ^11.5`; PSR-4 `Strain\ => src/`, `Strain\Tests\ => tests/`. `./dev composer install`. Ověř `./dev composer licenses` a zapiš licenci Infection do `README.md`; když není BSD-3-Clause ani MIT, zastav a nahlas to.
- [ ] **Step 3: Failing test.**
  ```php
  public function testYieldsInfectionMutationsForDefaultProfile(): void {
      $code = "<?php\nfunction f(\$a, \$b) {\n    return \$a > \$b && true;\n}\n";
      $sites = (new InfectionMutations(['@default' => true]))->forFile('/x/F.php', $code);
      $names = array_map(fn ($s) => $s->mutatorName, $sites);
      self::assertContains('GreaterThan', $names);
      self::assertContains('LogicalAnd', $names);
      self::assertContains('TrueValue', $names);
      foreach ($sites as $s) { self::assertSame(3, $s->startLine); self::assertLessThan($s->endPos, $s->startPos); }
  }
  public function testHonoursIgnoreAnnotationAndMutatorSelection(): void {
      $code = "<?php\n/** @infection-ignore-all */\nfunction f(\$a) { return \$a > 1; }\nfunction g(\$a) { return \$a > 1; }\n";
      $sites = (new InfectionMutations(['GreaterThan' => true]))->forFile('/x/F.php', $code);
      self::assertCount(1, $sites);
      self::assertSame(4, $sites[0]->startLine);
  }
  ```
- [ ] **Step 4:** `./dev vendor/bin/phpunit tests/Compiler/InfectionMutationsTest.php` – FAIL, třída neexistuje.
- [ ] **Step 5: Implementuj `InfectionMutations`.** Mutátory sestav přes `Infection\Mutator\MutatorResolver::resolve()` a `MutatorFactory::create($resolved, false)`. Soubor projdi stejným řetězem návštěvníků jako Infection (`Infection\PhpParser\NodeTraverserFactory`, na konci `MutationCollectorVisitor` s `NodeMutationGenerator`), aby platily jeho filtry (`LabelNodesAsEligibleVisitor`, ignorování anotací, `ParentConnector`). Pokrytí testy Infection nepředávej: filtr netestovaného kódu vynech nebo mu dej vše jako pokryté. Z každé `Mutation` vezmi atributy původního uzlu a `MutatedNode`.
- [ ] **Step 6:** Testy projdou. Commit `feat: infection mutators as a library`.

### Task 2: Přepis kódu na přepínače

**Files:**
- Create: `src/Compiler/SchemataRewriter.php`, `src/Compiler/RewriteResult.php`, `src/Compiler/MutantRecord.php`
- Test: `tests/Compiler/SchemataRewriterTest.php`

**Interfaces:**
- Consumes: `MutationSite` (Task 1).
- Produces:
  ```php
  final class MutantRecord {   // serializuje se do manifestu přes jsonSerialize()
      public function __construct(
          public readonly int $id, public readonly string $file, public readonly int $line,
          public readonly string $mutator, public readonly int $probe,
          public readonly string $state,        // 'ok' | 'unsupported'
          public readonly ?string $reason,      // jen u 'unsupported'
          public readonly string $diff,         // sjednocený diff původní/mutovaný řádek
      ) {}
  }
  final class RewriteResult {
      /** @param list<MutantRecord> $mutants */
      public function __construct(public readonly string $recordCode, public readonly string $mutateCode, public readonly array $mutants) {}
  }
  final class SchemataRewriter {
      /** @param list<MutationSite> $sites */
      public function rewrite(string $absPath, string $code, array $sites, int $slot): RewriteResult;
  }
  ```

Pravidla přepisu (to, co testy samy neurčí):

- Výraz s jedním mutantem: `(\Strain\Runtime\M::$id === N ? <mutovaný> : <původní>)`. S více mutanty: `match (\Strain\Runtime\M::$id) { N1 => …, N2 => …, default => <původní> }`.
- Záznamová varianta téhož místa: `(\Strain\Runtime\M::hit(N1, N2) ? null : <původní>)`; `hit` vrací vždy `false`.
- Příkaz: `if (\Strain\Runtime\M::$id === N) { <mutované příkazy> } else { <původní> }`; záznamová varianta `\Strain\Runtime\M::hit(N); <původní>`.
- Mutovaná větev obsahuje klon **původního** podstromu bez vnořených přepínačů. `<původní>` větev vnořené přepínače obsahuje.
- Sondy: v záznamové variantě se před každý příkaz v seznamech příkazů (těla funkcí, metod, uzávěrů, bloky `if`/cyklů/`try`, nejvyšší úroveň souboru) vloží `\Strain\Runtime\M::probe(P);`. `MutantRecord::$probe` je sonda nejbližšího obalujícího příkazu. Mutační varianta sondy nemá.
- `unsupported` s důvodem `const-context`: místo je uvnitř `Param`, `ClassConst`, `Const_`, `Property`, `AttributeGroup`, `EnumCase`, `Static_`, `Declare_`. Důvod `shape`: původní uzel není `Expr` ani `Stmt`, nebo mutovaný tvar nejde dosadit (výraz za příkaz a naopak). Kód takového místa zůstane beze změny.
- Místo se k uzlu AST páruje podle `(nodeClass, startPos, endPos)`.

- [ ] **Step 1: Failing testy** (pomocník `sites($code)` volá `InfectionMutations(['@default' => true])`):
  ```php
  public function testEachSwitchableMutantIdAppearsExactlyOnceInMutateVariant(): void {
      $code = "<?php\nfunction f(\$a,\$b,\$c){ return (\$a > 1 && \$b > 2) || \$c === 3; }\n";
      $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 7);
      foreach ($r->mutants as $m) {
          if ($m->state !== 'ok') { continue; }
          self::assertSame(1, preg_match_all('/(?<![0-9])' . $m->id . '(?![0-9])/', $r->mutateCode));
          self::assertSame(7, intdiv($m->id, 65536));
      }
  }
  public function testVariantsAreValidPhpAndBehaveLikeOriginalWhenSwitchIsOff(): void {
      // eval obou variant pod jiným jménem funkce; M::$id = 0
      // f(5,5,0) původní === f(5,5,0) mutační === f(5,5,0) záznamová, pro 6 kombinací vstupů
  }
  public function testActiveSwitchBehavesLikeTheInfectionMutant(): void {
      // pro každého 'ok' mutanta: nastav M::$id, výsledek mutační varianty na 6 vstupech
      // se rovná výsledku kódu, kde je místo nahrazené přímo $site->mutated
  }
  public function testDefaultParameterValueIsUnsupportedAndCodeUntouched(): void {
      $code = "<?php\nfunction f(\$a = true) { return \$a; }\n";
      $r = (new SchemataRewriter())->rewrite('/x/F.php', $code, $this->sites($code), 1);
      $m = array_values(array_filter($r->mutants, fn ($m) => $m->mutator === 'TrueValue'))[0];
      self::assertSame('unsupported', $m->state);
      self::assertSame('const-context', $m->reason);
      self::assertStringContainsString('$a = true', $r->mutateCode);
  }
  public function testRecordVariantReportsPointsAndProbes(): void {
      // eval záznamové varianty, zavolej f(); M::takeHits() obsahuje id mutantů na vyhodnocené
      // části výrazu a NEobsahuje id z části přeskočené zkratovým vyhodnocením;
      // M::takeProbes() obsahuje $probe těchto mutantů
  }
  public function testStatementMutantIsSwitchedWithIf(): void {
      // kód s voláním metody jako samostatným příkazem; mutátor MethodCallRemoval;
      // při zapnutém přepínači se metoda nezavolá, při vypnutém ano
  }
  ```
  Testy potřebují `M` z Tasku 4; v tomhle tasku si ji test nadefinuje jako dvojníka ve vlastním souboru `tests/Compiler/FakeM.php` se stejným jménem třídy a metodami `hit`, `probe`, `takeHits`, `takeProbes`.
- [ ] **Step 2:** Spusť, ověř FAIL.
- [ ] **Step 3:** Implementuj `SchemataRewriter::rewrite`. Soubor se parsuje dvakrát (jednou pro každou variantu), tisk přes `PhpParser\PrettyPrinter\Standard::prettyPrintFile`. Klon původního podstromu pro mutovanou větev se bere před přepsáním potomků.
- [ ] **Step 4:** Testy projdou. Commit `feat: schemata rewriter`.

### Task 3: Překlad projektu, cache a manifest

**Files:**
- Create: `src/Compiler/SlotRegistry.php`, `src/Compiler/ProjectCompiler.php`, `bin/strain-compile`
- Test: `tests/Compiler/ProjectCompilerTest.php`

**Interfaces:**
- Consumes: `InfectionMutations`, `SchemataRewriter`, `MutantRecord`.
- Produces:
  ```php
  final class SlotRegistry {            // <cache>/slots.json, slot se nikdy nepřiděluje znovu
      public function __construct(string $cacheDir);
      public function slotFor(string $absPath): int;   // první volný od 1
  }
  final class ProjectCompiler {
      /** @param list<string> $sourceFiles abs. cesty  @param array<string,mixed> $mutatorSettings */
      public function __construct(string $cacheDir, array $mutatorSettings);
      /** @return array{files: array<string, array{record:string, mutate:string}>, mutants: list<MutantRecord>, skippedFiles: array<string,string>} */
      public function compile(array $sourceFiles): array;      // zároveň zapíše <cache>/manifest.json
  }
  ```
  `bin/strain-compile <cacheDir> <soubor se seznamem zdrojáků> <soubor s JSON nastavením mutátorů>` – návratový kód 0, manifest v cache.

- [ ] **Step 1: Failing testy:**
  - `testWritesBothVariantsAndManifest` – dva soubory, manifest má oba klíče `files`, soubory variant existují a jdou `php -l`.
  - `testUnchangedFileIsServedFromCache` – druhý `compile()` nezmění mtime variant nezměněného souboru; po změně obsahu jednoho souboru se přeloží jen ten a jeho mutanti si drží stejný slot.
  - `testChangingMutatorSettingsInvalidatesCache`.
  - `testUnparsableFileIsSkippedAndReported` (Review Focus 1) – soubor `<?php function (` skončí v `skippedFiles` s důvodem a v `files` není.
  - `testVariantThatDoesNotCompileFallsBackToOriginal` (Review Focus 1) – podstrč přepisovači dvojníka, který vrátí neplatný kód; soubor není ve `files`, jeho mutanti mají `unsupported` / `rewrite-failed`.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** Implementuj. Klíč cache je `sha256(obsah . json nastavení . verze nástroje . slot)`. Každá zapsaná varianta se ověří `php -l` v podprocesu; výsledek se cachuje s variantou.
- [ ] **Step 4:** PASS. Commit `feat: project compiler with cache`.

### Task 4: Běhový přepínač a podstrčení souborů

**Files:**
- Create: `src/Runtime/autoload.php`, `src/Runtime/M.php`, `src/Runtime/SourceInterceptor.php`
- Delete: `tests/Compiler/FakeM.php` (testy Tasku 2 přejdou na skutečnou `M`)
- Test: `tests/Runtime/MTest.php`, `tests/Runtime/SourceInterceptorTest.php`

**Interfaces:**
- Produces:
  ```php
  namespace Strain\Runtime;
  final class M {
      public static int $id = 0;
      public static function hit(int ...$ids): bool;      // vždy false
      public static function probe(int $p): void;
      /** @return list<int> a vyprázdní */ public static function takeHits(): array;
      /** @return list<int> a vyprázdní */ public static function takeProbes(): array;
  }
  final class SourceInterceptor {
      /** @param array<string,string> $map abs. původní cesta => cesta náhrady */
      public static function enable(array $map): void;
      public static function disable(): void;
  }
  ```

- [ ] **Step 1: Failing testy:**
  - `M`: `hit(3, 5)` vrací `false`; `takeHits()` vrátí `[3, 5]` bez duplicit a podruhé `[]`; totéž sondy.
  - `testIncludeGetsReplacementButKeepsOriginalPath` – původní soubor `return [__FILE__, 'orig'];`, náhrada `return [__FILE__, 'repl'];`; po `enable` vrátí `include` původní cestu a `'repl'`.
  - `testNonIncludeReadsGetOriginalContent` (Review Focus 4) – `file_get_contents`, `fopen`+`fread`, `file()` a `highlight_file(…, true)` na mapovaném souboru vidí původní obsah.
  - `testUnmappedFilesAndOtherOperationsPassThrough` – `include` nemapovaného souboru, `is_file`, `filemtime`, `mkdir`, `rename`, `unlink`, `opendir` fungují jako bez obalu.
  - `testDisableRestoresNativeWrapper`.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** Implementuj. `SourceInterceptor` je obal nad protokolem `file`, který pro každou operaci dočasně vrátí nativní obal, provede ji a znovu se zaregistruje. Náhradu vrací jen při `stream_open` s příznakem `STREAM_OPEN_FOR_INCLUDE`.
- [ ] **Step 4:** PASS, včetně testů Tasku 2 se skutečnou `M`. Commit `feat: runtime switch and source interceptor`.

### Task 5: Běh testů PHPUnit uvnitř procesu

**Files:**
- Create: `src/Runtime/PhpUnitAdapter.php`, `src/Runtime/Outcome.php`
- Create: `tests/fixtures/project/` (`src/Calc.php`, `tests/*Test.php`, `phpunit.xml`, `vendor` jako symlink na vendor nástroje)
- Test: `tests/Runtime/PhpUnitAdapterTest.php` (každý test běží v odděleném procesu, protože adaptér mění globální stav PHPUnit)

**Interfaces:**
- Produces:
  ```php
  enum Outcome: string { case Pass = 'pass'; case Fail = 'fail'; case Warned = 'warned'; case Skipped = 'skipped'; }
  final class PhpUnitAdapter {
      public static function boot(string $phpunitXmlPath): self;      // jednou za proces
      /** @return array<class-string, list<string>> třída => testId v pořadí PHPUnit; znovu sestaví čerstvé objekty */
      public function build(): array;
      /** @return array<string, list<string>> testId => testId, na kterých závisí (tranzitivně) */
      public function dependencies(): array;
      /**
       * Pustí testy jedné třídy včetně příprav na úrovni třídy.
       * @param list<string>|null $only null = všechny
       * @param callable(string $testId): void $onStart
       * @param callable(string $testId, Outcome $o, float $ms): void $onEnd
       */
      public function runClass(string $class, ?array $only, callable $onStart, callable $onEnd): void;
  }
  ```
  `Outcome::Fail` = selhání nebo chyba. `Outcome::Warned` = test prošel, ale vyvolal PHP varování (`E_WARNING`).

Fixture testy pokrývají: procházející test, selhávající, vyhazující výjimku, vyvolávající `E_WARNING`, data provider se třemi sadami, `#[Depends]`, třídu se `setUpBeforeClass`/`tearDownAfterClass` (počítadlo ve statické vlastnosti).

- [ ] **Step 1: Failing testy:**
  - `testBuildListsTestsFromPhpunitXmlInOrder` – přesný seznam `testId` včetně tří `with data set`.
  - `testRunClassReportsOutcomes` – mapování na čtyři hodnoty `Outcome` podle fixture.
  - `testClassLevelHooksRunOncePerRunClass` – počítadlo `setUpBeforeClass` je po `runClass` rovno 1, i když `$only` vybere jediný test.
  - `testOnlyNarrowsToGivenTestsAndKeepsOriginalOrder`.
  - `testDependenciesAreReported` a `testDependentTestRunsWhenItsDependencyIsIncluded`.
  - `testSecondBuildGivesFreshObjects` – po `runClass` a novém `build()` jde třída pustit znovu se stejnými výsledky.
  - `testTestOutputDoesNotLeak` – test, který dělá `echo`, nic nevypíše na výstup procesu.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** Implementuj nad PHPUnit 11.5: konfiguraci načti přes `PHPUnit\TextUI\Configuration\Builder`, sadu sestav stejně jako PHPUnit z `phpunit.xml`, výsledky sbírej odběratelem událostí zaregistrovaným před `Event\Facade::seal()`. Třída se pouští jako `TestSuite` zúžená na vybrané testy. Všechno vnitřní API PHPUnit zůstane v tomhle jednom souboru.
- [ ] **Step 4:** PASS. Commit `feat: in-process phpunit adapter`.

### Task 6: Záznamový běh

**Files:**
- Create: `src/Runtime/RecordRun.php`, `bin/strain-worker`
- Test: `tests/Runtime/RecordRunTest.php` (pouští `bin/strain-worker` jako podproces nad fixture projektem přeloženým Taskem 3)

**Interfaces:**
- Consumes: `M`, `SourceInterceptor`, `PhpUnitAdapter`, `manifest.json`.
- Produces: `bin/strain-worker record <projectDir> <phpunitXml> <cacheDir>` zapíše `recording.json` (formát výše). Návratové kódy: 0 v pořádku, 2 výchozí testy neprošly (jména padajících testů na stderr), 3 chybí `pcntl`/`posix`.
  ```php
  final class RecordRun {
      public function __construct(PhpUnitAdapter $adapter);
      /** @return array recording (tvar recording.json) */
      public function run(): array;
  }
  ```

- [ ] **Step 1: Failing testy:**
  - `testRecordsPointsProbesAndDurationsPerTest` – test, který volá jen `Calc::add`, má v `points` jen mutanty z `add`; `ms > 0`; `class` sedí.
  - `testShortCircuitedExpressionIsProbeHitButNotPointHit` – u `Calc::both($a, $b)` s `$a && $b` a testem jen pro `$a = false` je mutant na `$b` v `probes` přes svou sondu, ale ne v `points`.
  - `testPointsReachedOnlyOutsideTestsAreReportedSeparately` – kód volaný jen z data provideru je v `outsidePoints` a u žádného testu.
  - `testFailingBaselineExitsWithCode2AndNamesTheTests` (Review Focus 5).
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** Implementuj. Worker načte `vendor/autoload.php` projektu, `src/Runtime/autoload.php`, zapne `SourceInterceptor` s mapou na záznamové varianty a teprve potom `PhpUnitAdapter::boot`. Zásahy zaznamenané mezi testy (při `build()`, v přípravách tříd) jdou do `outsidePoints`.
- [ ] **Step 4:** PASS. Commit `feat: recording run`.

### Task 7: Plán mutačního běhu

**Files:**
- Create: `src/Runtime/MutationPlan.php`
- Test: `tests/Runtime/MutationPlanTest.php` (čisté jednotkové testy nad poli)

**Interfaces:**
- Produces:
  ```php
  final class MutationPlan {
      /**
       * @param list<array> $mutants  manifest['mutants']
       * @param array $recording      recording.json
       * @return array{
       *   decided: array<int, string>,                       // id => stav bez spuštění
       *   toRun: list<array{id:int, timeout:float, classes: list<array{class:string, tests:list<string>}>}>
       * }
       */
      public static function build(array $mutants, array $recording, bool $precise, float $maxTimeout): array;
  }
  ```

Rozhodovací pravidla, v tomhle pořadí:
1. `state === 'unsupported'` → `unsupported`.
2. Bod nezasáhl žádný test, ale je v `outsidePoints` → `out-of-reach`.
3. Bod nezasáhl žádný test: když sondu zasáhl některý test a není `$precise` → `escaped`; jinak → `uncovered`.
4. Jinak do `toRun`: testy, které bod zasáhly, plus jejich závislosti; seskupené po třídách; třídy od nejmenšího součtu `ms`; uvnitř třídy původní pořadí. `timeout = min($maxTimeout, 5 × součet ms / 1000 + 1.0)`.

- [ ] **Step 1: Failing testy,** jeden na každé pravidlo, plus: `testPreciseTurnsLineCoveredIntoUncovered`, `testDependenciesAreAddedOnce`, `testTimeoutIsCappedByMax` (součet 10 000 ms, `$maxTimeout = 10.0` → `10.0`), `testTimeoutFloor` (součet 2 ms → `1.01`).
- [ ] **Step 2:** FAIL. **Step 3:** Implementuj. **Step 4:** PASS. Commit `feat: mutation plan`.

### Task 8: Fork a vyhodnocení mutantů

**Files:**
- Create: `src/Runtime/ForkRunner.php`
- Modify: `bin/strain-worker` (režim `mutate`)
- Modify: `tests/fixtures/project/` (přidat `Calc::spin()` s cyklem, který se po mutaci nezastaví, a `Calc::quit()` s podmíněným `exit`)
- Test: `tests/Runtime/ForkRunnerTest.php` (podproces nad fixture projektem)

**Interfaces:**
- Consumes: `MutationPlan::build`, `PhpUnitAdapter`, `M`, `SourceInterceptor`.
- Produces: `bin/strain-worker mutate <projectDir> <phpunitXml> <cacheDir> --jobs=N [--no-warm] [--precise] [--timeout=S]` zapíše `results.json`. Průběh hlásí na stderr jedním znakem na mutanta (`.` killed, `M` escaped, `T` timeout, `E` error), pokud není `--no-progress`.
  ```php
  final class ForkRunner {
      public function __construct(PhpUnitAdapter $adapter, int $jobs, bool $warm);
      /** @param list<array> $toRun z MutationPlan  @return array<int,string> id => killed|escaped|timeout|error */
      public function run(array $toRun, callable $onResult): array;
  }
  ```

Chování potomka: nastaví `M::$id`, `pcntl_alarm((int) ceil($timeout))`, pustí třídy podle plánu; při prvním `Outcome::Fail` nebo `Outcome::Warned` skončí kódem 1; po všech testech kódem 0. Rodič: kód 0 → `escaped`, 1 → `killed`, jiný kód → `error`, ukončení signálem → `timeout`. Rodič navíc potomka po `timeout + 2 s` zabije `SIGKILL`. Zahřátí: rodič před prvním forkem pustí všechny třídy jednou a pak zavolá `build()` znovu.

- [ ] **Step 1: Failing testy:**
  - `testKnownMutantsAreKilledAndEscaped` – ve fixture je `Calc::add` plně otestovaný (mutant `Plus` → `killed`) a `Calc::max` má test bez hraničního případu (mutant `GreaterThan` → `escaped`).
  - `testInfiniteLoopMutantTimesOut` – s `--timeout=1` je mutant ve `spin()` `timeout` a celý běh skončí do 10 s.
  - `testExitInMutatedCodeIsKilledAndOutputStaysClean` (Review Focus 3) – mutant v `quit()` je `killed`; stdout workeru je prázdný, i když fixture test dělá `echo` a jeden nechá otevřený `ob_start()`.
  - `testWarmAndColdGiveIdenticalResults`.
  - `testJobsLimitIsRespectedAndResultsAreComplete` – s `--jobs=4` má `results.json` záznam pro každého mutanta z `toRun`.
  - `testWarningTriggeringTestKillsTheMutant`.
- [ ] **Step 2:** FAIL. **Step 3:** Implementuj. **Step 4:** PASS. Commit `feat: fork runner`.

### Task 9: Konfigurace, příkazová řádka, skóre a reporty

**Files:**
- Create: `src/Config/InfectionConfig.php`, `src/Report/Scores.php`, `src/Report/ConsoleReport.php`, `src/Report/InfectionJsonReport.php`, `src/Cli/RunCommand.php`, `bin/strain`
- Test: `tests/Config/InfectionConfigTest.php`, `tests/Report/ScoresTest.php`, `tests/Report/InfectionJsonReportTest.php`, `tests/Cli/RunCommandTest.php`

**Interfaces:**
- Produces:
  ```php
  final class InfectionConfig {
      public static function load(string $projectDir, ?string $explicitPath): self;  // infection.json5, .json5.dist, .json, .json.dist
      /** @var list<string> */ public readonly array $sourceFiles;     // po uplatnění source.directories a source.excludes
      /** @var array<string,mixed> */ public readonly array $mutators; // výchozí ['@default' => true]
      public readonly string $phpunitXml; public readonly string $tmpDir;
      public readonly float $timeout;      // výchozí 10.0
      public readonly int|string $threads; // číslo nebo 'max'
      public readonly ?float $minMsi; public readonly ?float $minCoveredMsi;
      public readonly ?string $jsonLogPath;   // logs.json
      /** @var list<string> */ public readonly array $warnings;        // nepodporované klíče
  }
  final class Scores {
      /** @param array<int,string> $states id => stav */
      public static function from(array $states): self;
      public readonly int $total, $killed, $escaped, $timedOut, $errored, $notCovered, $unsupported, $outOfReach;
      public readonly float $msi, $coveredMsi, $mutationCodeCoverage;
  }
  ```

Vzorce (jako Infection, zaokrouhlení na 2 místa): `total` nepočítá `unsupported` ani `out-of-reach`. `msi = 100 × (killed + timedOut + errored) / total`. `coveredMsi` má ve jmenovateli `total − notCovered`. `mutationCodeCoverage = 100 × (total − notCovered) / total`. Při nulovém jmenovateli je výsledek `0.0`.

Přepínače: `--configuration=`, `--threads=` (číslo nebo `max` = počet jader), `--min-msi=`, `--min-covered-msi=`, `--filter=` (čárkami oddělené cesty nebo jejich části), `--show-mutations` , `--no-progress`, `--precise`, `--no-warm`, `--check-warm`. Přepínač přebíjí konfiguraci.

Návratové kódy `bin/strain`: 0 v pořádku; 1 skóre pod `minMsi` nebo `minCoveredMsi`; 2 výchozí testy neprošly; 3 chybí rozšíření nebo je konfigurace neplatná.

JSON report má tvar Infection: klíč `stats` s poli `totalMutantsCount`, `killedCount`, `notCoveredCount`, `escapedCount`, `errorCount`, `syntaxErrorCount` (0), `skippedCount` (`unsupported` + `out-of-reach`), `ignoredCount` (0), `timeOutCount`, `killedByStaticAnalysisCount` (0), `msi`, `mutationCodeCoverage`, `coveredCodeMsi`; a seznamy `escaped`, `timeouted`, `killed`, `errored`, `uncovered`, kde položka je `{"mutator": {"mutatorName", "originalFilePath", "originalStartLine"}, "diff"}`.

Souhrn do konzole vždy uvádí počty `unsupported` po důvodech a `out-of-reach`, a ve výchozím režimu i skóre přesného počítání vedle srovnávacího.

`--check-warm` pustí mutační běh dvakrát (se zahřátím a bez) a vypíše mutanty s rozdílným stavem; když nějací jsou, kód 1.

- [ ] **Step 1: Failing testy:**
  - Konfigurace: načtení JSON5 s komentáři a čárkou na konci; `source.excludes`; neznámý klíč skončí ve `warnings` a nevyhodí výjimku; výchozí hodnoty; chybějící soubor → výjimka s cestami, které se zkoušely.
  - Skóre: `['killed'×6, 'escaped'×2, 'timeout'×1, 'uncovered'×1, 'unsupported'×3]` → `total 10`, `msi 70.0`, `coveredMsi 77.78`, `mutationCodeCoverage 90.0`; prázdný vstup → samé nuly (Review Focus 5).
  - JSON report: klíče `stats` přesně podle seznamu výše, položka `escaped[0]` má tři pole `mutator` a `diff`.
  - CLI nad fixture projektem: běh skončí kódem 0 a vypíše souhrn; `--min-msi=100` → kód 1; fixture s padajícím testem → kód 2 a jména testů; `--precise` změní `notCovered`; `--threads=max` projde.
  - `testMissingPcntlIsReportedBeforeAnyWork` (Review Focus 2) – `RunCommand` dostane seznam načtených rozšíření parametrem; bez `pcntl` vrátí 3, zpráva obsahuje `pcntl` a `docker-php-ext-install pcntl`, a cache složka nevznikne.
- [ ] **Step 2:** FAIL. **Step 3:** Implementuj. `RunCommand` pouští `bin/strain-compile` a `bin/strain-worker` jako podprocesy stejným binárním souborem PHP (`PHP_BINARY`). **Step 4:** PASS. Commit `feat: cli, infection config, scores and reports`.

### Task 10: Benchmark a shoda s Infection

**Files:**
- Create: `bench/Dockerfile`, `bench/run.sh`, `bench/compare.php`, `bench/README.md`
- Create: `docs/benchmarks/2026-12-klivo-cms.md` (výsledky)

**Interfaces:**
- Consumes: `bin/strain`, JSON report (Task 9), JSON report Infection.
- Produces: `bench/run.sh <kopie projektu> <infection.json5> <threads>` vypíše pro oba nástroje medián celkového času ze tří běhů a zavolá `bench/compare.php <infection.json> <strain.json>`, který vypíše: počet mutantů jen v Infection, jen v nástroji, společných; shodu stavů na společných v procentech; seznam rozdílů `soubor:řádek mutátor infection→strain`.

Prostředí: `bench/Dockerfile` vychází z PHP image s Xdebug (pro Infection) a přidává `pcntl`. Projekt se měří v kopii, do které se nic z nástroje nezapisuje; nikdy v `~/maya-projects/klivo-cms`. Kopie z prototypu je v `/private/tmp/claude-501/s/983026788199/scratchpad/klivo-bench/app`; když tam není, vyrob ji znovu `rsync`em bez `.git`, `node_modules`, `log`, `temp`, `uploads`, `.env*`, `.workspaces`. Infection 0.35.16 jako `infection.phar`. Čas Infection zahrnuje jeho úvodní běh s pokrytím, čas nástroje překlad s prázdnou cache a záznamový běh.

- [ ] **Step 1:** Napiš `bench/compare.php` s testem `tests/Bench/CompareTest.php` nad dvěma ručně psanými JSON soubory (3 společné, 1 rozdílný stav, 1 jen v Infection → 66,67 % shoda, správné počty).
- [ ] **Step 2:** Spusť benchmark na modulu Automations (zdroj `src/Automations`, testy `tests/Unit/Automations`, profil `@default`) s 1 a s 9 procesy. Zapiš tabulku do `docs/benchmarks/2026-12-klivo-cms.md`.
- [ ] **Step 3: Vyhodnoť proti cílům spec kap. 3.** Závazné: celkové zrychlení ≥ 8× při stejném počtu procesů; nástroj generuje ≥ 99 % mutantů Infection, které nejsou `unsupported`, a žádné navíc; shoda stavů ≥ 99 %. Každý rozdíl projdi a zapiš jeho příčinu. Když je příčinou pravidlo, kdy test mutanta zabíjí (riskantní testy, deprekace, upozornění), uprav `Outcome`/`ForkRunner` tak, aby odpovídal Infection, přidej k tomu test do Tasku 5 nebo 8 a měření zopakuj.
- [ ] **Step 4:** Spusť `bin/strain --check-warm` na Automations; zapiš počet rozdílů (očekávání z prototypu: 0).
- [ ] **Step 5:** Změř celou unit sadu klivo-cms (testsuite `Unit`, zdroj `src`). Testy, které v kopii padají kvůli chybějícímu prostředí, vyřaď přes `phpunit.xml` benchmarku a jejich počet zapiš. Zapiš čas obou nástrojů, počet mutantů a rozpad `unsupported` po důvodech. Zrychlení pod 5× nahlas jako nález, neopravuj ho v tomhle plánu.
- [ ] **Step 6:** Do `docs/benchmarks/2026-12-klivo-cms.md` doplň seznam mutátorů s největším počtem `unsupported` jako vstup pro plán 2. Commit `docs: benchmark against infection on klivo-cms`.
