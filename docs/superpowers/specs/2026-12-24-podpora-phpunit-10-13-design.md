# Podpora PHPUnit 10.5, 12 a 13 a příprava vydání 0.1.0 – návrh

Schváleno 24. 12. 2026 s rozšířením: instalace přes Composer pod jménem `mesour/php-strain`, README pro
uživatele, CI na GitHubu a seznam změn patří do stejného plánu (kap. 4.7–4.9); všechno je podmínkou 0.1.0.

Datum: 2026-12-24. Podklad: `docs/research/2026-12-24-phpunit-10-13-survey.md` (průzkum s pokusy na všech
čtyřech verzích) a prototyp `docs/research/phpunit-survey-prototype/PhpUnitAdapter.php.txt` (kód na
vyhození: smí se číst, nic se z něj nepřebírá bez testu).

## 1. Záměr a proč

php-strain dnes funguje jen s PHPUnit 11.5. Většina udržovaných knihoven mezitím přešla na PHPUnit 12 a 13
a část zůstává na 10.5. Bez podpory dalších verzí nejde nástroj použít mimo projekty na 11.5 a nejde ani
postavit veřejný benchmark proti Infection (z vybraných kandidátů sedí dnes dva ze čtyř).

Průzkum ukázal, že to není velká práce: nástroj vždy běží proti PHPUnit cílového projektu, asi 70 %
adaptéru je pro všechny čtyři verze stejné a narychlo upravená kopie (asi 40 řádků) dává na testovacím
projektu na všech verzích stejné výsledky jako dnes na 11.5.

Průzkum zároveň našel dvě chyby, které platí už dnes, a ty se opraví jako první.

## 2. Cíle, ne-cíle, čemu se vyhnout

**Cíle**

- Projekt s PHPUnit 10.5, 11.5, 12 nebo 13 dostane stejné chování: stejné stavy mutantů, stejná odmítnutí,
  stejné kódy ukončení.
- Jiná hlavní verze PHPUnit se odmítne srozumitelně kódem 3, ne syrovou chybou.
- Co PHPUnit v dané verzi umí a nástroj ne, se buď odmítne kódem 3, nebo je uvedené v README jako
  nepodporované. Nic se tiše neignoruje tak, aby vznikl špatný stav mutanta.
- Sada projektu ověřuje adaptér proti všem čtyřem verzím jedním příkazem.
- Opravené dnešní chyby: filtr hlášení se nikdy nepoužil; `composer install` na PHP 8.3 selže.

**Ne-cíle**

- PHP pod 8.3 (nástroj ho vyžaduje kvůli Infection jako knihovně mutátorů).
- Skutečná podpora `#[Repeat]` a `#[Retry]` z PHPUnit 13; zatím se odmítnou.
- Podpora rozšíření PHPUnit, izolace procesů a PHPT; odmítají se jako dnes.
- Distribuce jako PHAR. Instalace je přes Composer do projektu; konflikt závislostí s projektem (hlavně
  přesně připnuté `infection/infection 0.35.16`) je uvedený v README jako omezení.
- Samotné označení verze `0.1.0` a registrace na Packagistu; to přijde po ověření na veřejných knihovnách
  (samostatný plán) a po výslovném souhlasu.
- Starší minor verze (10.0–10.4, 11.0–11.4). Ověřuje se nejnovější minor každé hlavní verze.

**Čemu se vyhnout**

- Čtyři kopie adaptéru, které se rozejdou.
- Rozdíl chování mezi verzemi, který není vidět (v jedné verzi se nastavení ctí, v jiné tiše ne).
- Testy, které běží jen proti 11.5 a o ostatních verzích nic neříkají.

## 3. Přístupy

**A. Jeden adaptér, kontroly schopností a jeden malý šev podle verze (zvoleno).** Společný kód zůstává
jeden. Liší se jen start a stavba a řazení sady; ty jdou za malé vnitřní rozhraní s jednou implementací
pro 10–12 a jednou pro 13. Drobné rozdíly řeší `class_exists` / `method_exists`. Verze se volí při startu
podle `PHPUnit\Runner\Version`.

**B. Samostatný adaptér na každou hlavní verzi.** Čisté oddělení, ale 70 % kódu čtyřikrát; každá oprava
se musí udělat čtyřikrát.

**C. Řídit PHPUnit zvenčí přes příkazovou řádku.** Nezávislé na vnitřku PHPUnit, ale ztrácí se celý
princip nástroje (jeden zahřátý proces a větvení).

Volím A.

## 4. Návrh

### 4.1 Opravy dnešního stavu (jdou první, samostatně použitelné)

- **Filtr hlášení.** Adaptér hledá `PHPUnit\Runner\IssueFilter`, která neexistuje; správně je
  `PHPUnit\TestRunner\IssueFilter` (11.5, 12, 13). Důsledek dnes: `#[IgnoreDeprecations]`,
  `restrictDeprecations/Notices/Warnings` a `ignoreSuppressionOf*` se ignorují a test, který PHPUnit bere
  jako úspěšný, vyjde jako varování. Oprava s testem, který dnes selhává.
- **Kontrola verze.** Při startu se zjistí hlavní verze PHPUnit projektu; mimo 10–13 konec kódem 3
  s hláškou, která verzi jmenuje. Do dokončení jednotlivých verzí se odmítá i ta, která ještě hotová není.
- **Zámek závislostí.** `composer.json` dostane `config.platform.php` 8.3 a zámek se přepočítá, aby
  `composer install` na PHP 8.3 prošel.
- **Baseline hlášení a spouštěče deprekací** (`<source baseline>`, nastavení deprecation triggers) se
  dnes nenačítají, podle čtení kódu. Nejdřív pokus, který to potvrdí nebo vyvrátí. Když platí: buď se
  načtou stejnými třídami jako v PHPUnit (pokud jde o pár řádků), nebo se takový projekt odmítne kódem 3.
  Tiše ignorovat se nesmí.

### 4.2 Testování proti více verzím

- Pro každou verzi vlastní adresář s `composer.json` a zámkem, ve kterém je jen `phpunit/phpunit`
  (10.5, 11.5, 12, 13).
- Testovací projekt si `vendor` vybírá proměnnou prostředí. Testy adaptéru a běhu už dnes pouštějí každý
  scénář v podprocesu s `vendor` testovacího projektu, takže sada nástroje zůstává na PHPUnit 11.5 a mění
  se jen to, co podproces načte.
- Jeden příkaz pustí testy závislé na adaptéru proti všem čtyřem verzím a vypíše výsledek po verzích.
- Obraz Dockeru s PHP 8.3 vedle dnešního 8.4, aby šlo 10.5, 11.5 a 12 ověřit i na nejnižším podporovaném
  PHP. PHPUnit 13 vyžaduje PHP 8.4.1.
- Test, který na dané verzi nemá smysl (funkce v ní neexistuje), se přeskočí s důvodem; nesmí tiše projít.

### 4.3 PHPUnit 12

Neupravený adaptér dává stejné výsledky. Doplní se:

- událost `PhpunitNoticeTriggered` a nastavení `failOnPhpunitNotice` (jinak mutant, který způsobí
  hlášení PHPUnit, vyjde `escaped`, kde by PHPUnit běh shodil);
- `#[IgnorePhpunitWarnings]` (jinak falešné `killed` nebo falešné selhání baseline);
- bootstrap pro jednotlivou sadu testů (`bootstrapForTestSuite`): načíst, nebo odmítnout kódem 3;
- přesunutá třída PHPT v hlášce.

### 4.4 PHPUnit 10.5

- Chybějící `DeprecationCollector\Facade` při startu.
- Verze 10.5 nemá `IssueFilter`; náhradní větev převezme stejné kontroly, jaké dělá sběrač výsledků
  v 10.5 (`ignoredByTest`, `ignoredByBaseline`, `ignoreSuppressionOf*`, `restrict*`).

### 4.5 PHPUnit 13

- Šev pro start a stavbu sady: nové povinné argumenty (`Emitter`), `ReorderPipeline` místo řadiče,
  odstraněná `NullResultCache` a `isRunClassInSeparateProcess`.
- `#[Repeat]` a `#[Retry]`: odmítnout kódem 3 (dnes dávají špatné výsledky: opakování splynou do jednoho
  testu, zopakovaný úspěšný test vyjde jako přeskočený).
- `ErrorHandler` se nově instaluje nad existující handler a volá ho. Fixture s bootstrapem, který si
  instaluje vlastní handler (jako Symfony a Laravel), musí dát stejné výsledky jako na 11.5.
- `<phpunit timeout>`: ignoruje se (nástroj má vlastní limity) a je to v README.
- Filtry deprekací nastavované jen v `Application`: nejsou použité, takže deprekace, které by PHPUnit
  ignoroval, shodí baseline při `failOnDeprecation` (hlasitě, kód 2). Je to v README jako omezení; kdyby
  šly použít pár řádky stejnými třídami, použijí se.
- Všechno z kap. 4.3.

### 4.6 Dokumentace

README: podporované verze PHPUnit a PHP v tabulce, co se v které verzi odmítá a co se ignoruje.

### 4.7 Instalace přes Composer

- Balíček se jmenuje `mesour/php-strain` (na Packagistu volné, ověřeno 24. 12. 2026), typ `library`,
  licence BSD-3-Clause, položka `bin` s `bin/strain`.
- `composer require --dev mesour/php-strain` v cizím projektu dá `vendor/bin/strain`, který běží. Dnes by
  neběžel: `bin/strain` načítá `vendor/autoload.php` vedle sebe, a ten po instalaci do projektu neexistuje.
  Vstupní skripty najdou autoloader v obou rozloženích (samostatný checkout i `vendor/mesour/php-strain`).
- Pracovní proces dál nenačítá nic kromě `src/Runtime` a autoloaderu projektu.
- Ověření: test, který do prázdného dočasného projektu nainstaluje balíček z místní cesty (Composer `path`
  repository), přidá malou třídu a test a spustí `vendor/bin/strain` s kódem 0 a neprázdným výsledkem.

### 4.8 README pro uživatele a seznam změn

README: co nástroj dělá a pro koho je, požadavky (PHP, `pcntl`, PHPUnit, Linux/macOS), instalace, první
spuštění, konfigurace (`infection.json5`), přehled voleb, kódy ukončení, jak číst výstup a stavy mutantů,
srovnání s Infection (co je stejné, co chybí), známá omezení, vývoj. Čísla jen ta, která jsou
v `docs/benchmarks/`, s odkazem a s tím, že jsou z jednoho neveřejného projektu.
`CHANGELOG.md` s oddílem „Unreleased“.

### 4.9 CI na GitHubu

Workflow GitHub Actions: sada nástroje na PHP 8.3 a 8.4 a matice adaptéru PHP 8.3 × {10.5, 11.5, 12}
a PHP 8.4 × {10.5, 11.5, 12, 13}. Bez tajných údajů, bez publikování čehokoli. Spouští se na push
a pull request.

## 5. Ověření

- Test filtru hlášení, který na dnešním kódu selže (`#[IgnoreDeprecations]` → PHPUnit OK, nástroj
  „warned“).
- Nepodporovaná hlavní verze → kód 3 s verzí v hlášce.
- Matice: všechny testy závislé na adaptéru projdou proti 10.5, 11.5, 12 a 13 na PHP 8.4 a proti 10.5,
  11.5 a 12 na PHP 8.3.
- Celý nástroj od kompilace po výsledky dá na testovacím projektu pro každou verzi stejný `results.json`.
- Pro každou novinku z kap. 4.3–4.5 fixture, který bez úpravy dává špatný výsledek nebo pád.
- `composer install` na PHP 8.3 projde.

## 6. Pořadí

1. Opravy dnešního stavu (4.1).
2. Testování proti více verzím (4.2).
3. PHPUnit 12.
4. PHPUnit 10.5.
5. PHPUnit 13.
6. Instalace přes Composer.
7. README pro uživatele a seznam změn.
8. CI na GitHubu.

Po kroku 1 je nástroj opravený pro dnešní uživatele; po každém dalším kroku je použitelná další verze.

## 7. Ponecháno na staviteli

- Jména a umístění švu, adresářů s verzemi a proměnné prostředí.
- Jestli se baseline hlášení a filtry deprekací načtou, nebo odmítnou (podle toho, kolik kódu to je).
- Přesné znění hlášek (anglicky).
