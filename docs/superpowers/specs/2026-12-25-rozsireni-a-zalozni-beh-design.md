# Rozšíření PHPUnit a záložní běh v samostatném procesu – návrh

Datum: 2026-12-25. Rozhodnutí uživatele z 24. 12. 2026: obojí je podmínkou vydání 0.1.0. Staví na plánu
`docs/superpowers/plans/2026-12-24-podpora-phpunit-10-13.md` (musí být hotový dřív).

## 1. Záměr a proč

php-strain dnes odmítne (kód 3) každou sadu, která má rozšíření PHPUnit, izolaci procesů nebo PHPT testy,
a skončí chybou (kód 2), když některý test nejde ve stejném procesu pustit znovu. Infection takové sady
zvládá, protože každého mutanta pouští v novém procesu přes příkazovou řádku PHPUnit. Paušální odmítání je
hlavní důvod, proč by někdo zůstal u Infection.

Cíl: **nástroj funguje na každém projektu s PHPUnit 10.5–13, na kterém funguje Infection** – rychle tam,
kde sdílený proces stačí, a pomaleji ve zbytku. Nic se neodmítá jen proto, že to sdílený proces neumí.

## 2. Cíle, ne-cíle, čemu se vyhnout

**Cíle**

- Sady s rozšířeními PHPUnit běží ve sdíleném procesu jako ostatní.
- Testy, které sdílený proces spustit neumí nebo nesmí, se pro mutanty, které pokrývají, pouští v novém
  procesu příkazovou řádkou PHPUnit („záložní běh“). Týká se to jen těchto testů; zbytek sady zůstává rychlý.
- Přepínač, který pošle do záložního běhu celou sadu, pro případy, kdy sdílený proces nevyhovuje vůbec.
- Stav mutanta je stejný, ať test běžel ve sdíleném procesu, nebo v záložním běhu.
- Uživatel vidí, kolik testů a mutantů šlo záložním během a proč.

**Ne-cíle**

- Pest, Codeception, PhpSpec. Záložní běh k nim otevírá cestu, ale tento plán je neřeší.
- Rychlost záložního běhu srovnatelná se sdíleným procesem. Cílem je být nejvýš tak pomalý jako Infection
  na stejných mutantech.
- Windows, běh bez `pcntl`.
- Háčky pro databázi při větvení procesů (samostatné téma).

**Čemu se vyhnout**

- Tiché přeřazení do záložního běhu, které uživatel nevidí a které mu nevysvětlitelně zpomalí běh.
- Dva zdroje pravdy o tom, co test pokrývá (záznam ve sdíleném procesu a záznam v záložním běhu se musí
  skládat do jednoho `recording.json` stejného tvaru).
- Rozšíření, které ve sdíleném procesu běží jinak než pod PHPUnit, aniž by to něco zachytilo.

## 3. Přístupy

**A. Hybrid po testech (zvoleno).** Sdílený proces zůstává výchozí. Záložní běh dostanou jen testy, které
to potřebují; pro mutanta se nejdřív pustí jeho testy ze sdíleného procesu (levné) a teprve když ho
nezabijí, pustí se jeho záložní testy v novém procesu.

**B. Přepínač pro celou sadu.** Buď všechno sdíleně, nebo všechno přes příkazovou řádku. Jednoduché, ale
jeden test s izolací procesu by zpomalil celý projekt na úroveň Infection.

**C. Naučit sdílený proces všechno** (izolaci procesů spouštět vlastním větvením, PHPT vlastním během).
Nejrychlejší, ale je to přepis kusu PHPUnit pro každou hlavní verzi zvlášť.

Volím A; B z něj vyjde jako krajní případ (přepínač „všechno záložně“).

## 4. Návrh

### 4.1 Rozšíření PHPUnit ve sdíleném procesu

- Adaptér zavede rozšíření z konfigurace stejně jako `PHPUnit\TextUI\Application` dané verze
  (`ExtensionBootstrapper` s fasádou rozšíření), před uzamčením událostí. Rozšíření z adresáře PHAR se
  načtou stejně jako v PHPUnit, nebo se sada pošle celá do záložního běhu, pokud to nejde pár řádky.
- Rozšíření poslouchají události běhu (`TestRunner\Started`, `Configured`, `ExecutionStarted`,
  `TestSuite\Started`…), které adaptér dnes nevysílá. Adaptér je vyšle ve stejném pořadí jako PHPUnit až po
  začátek provádění, jednou v rodiči před větvením. Události konce běhu (`ExecutionFinished`,
  `TestRunner\Finished`) se nevysílají v potomcích, kteří končí zabitím; v záznamovém běhu a v rodiči se
  vyšlou na konci.
- Požadavky rozšíření na výstup (`replaceOutput` a podobné) se ignorují; nástroj výstup PHPUnit netiskne.
  Požadavek na sběr pokrytí (`requireCodeCoverageCollection`) sdílený proces nesplní → celá sada jde do
  záložního běhu s hláškou proč.
- Pojistka: stávající kontroly (zahřívání, kontrola testů „bez mutanta“) platí i s rozšířeními. Test, který
  s rozšířením při opakovaném spuštění neprojde, se přeřadí do záložního běhu (kap. 4.3), neshodí běh.

### 4.2 Záložní běh: jak se pouští

- Nový proces: `php <phpunit projektu> --configuration <xml> --filter <přesný výběr>` nad zkompilovaným
  kódem s přepínači. Aktivní mutant se předá proměnnou prostředí; tu čte malý zaváděcí soubor, který zapne
  podávání zkompilovaných souborů (`SourceInterceptor`) a nastaví mutanta dřív, než se načte cokoli
  z projektu.
- Zaváděcí soubor se musí dostat i do procesů, které si PHPUnit pouští sám (izolace procesů, PHPT). Proto
  se nezavádí bootstrapem PHPUnit, ale nastavením PHP, které dědí všichni potomci (`auto_prepend_file`
  přes adresář s dodatečným `.ini` v proměnné prostředí `PHP_INI_SCAN_DIR`). **Tohle je první krok plánu
  jako pokus:** ověřit na PHPUnit 10.5–13, že se zaváděcí soubor načte v potomkovi izolovaného testu
  i v PHPT. Když ne, hledá se jiná cesta dřív, než se staví zbytek.
- Výsledek: kód ukončení PHPUnit 0 = testy prošly (mutant nezabit), nenulový = zabit; vypršení limitu
  = `timeout`; pád spouštění, který není selháním testu (např. chyba zaváděcího souboru) = chyba nástroje,
  kód 2. Rozlišení selhání testu od chyby nástroje nesmí stát jen na kódu ukončení: zaváděcí soubor zapíše
  značku, že doběhl, a běh bez značky je chyba nástroje.
- Časový limit: stejné pravidlo jako u sdíleného procesu, počítané z časů naměřených v záložním záznamu
  (tedy včetně startu procesu). Po vypršení se zabije celá skupina procesů.
- Souběh: záložní běhy se počítají do `--threads` stejně jako potomci sdíleného procesu.

### 4.3 Které testy jdou do záložního běhu

Jednotkou je test (se všemi datovými sadami); testy jedné třídy se pro jednoho mutanta pouští jedním
procesem.

1. **Podle sady, předem:** testy a třídy s izolací procesů (atributy i `processIsolation="true"` pro celou
   sadu), PHPT testy, `#[Repeat]`/`#[Retry]` na PHPUnit 13, a všechno, co adaptér dnes odmítá jako
   nepodporované na úrovni testu nebo třídy.
2. **Podle chování, zjištěno za běhu:** test, který ve sdíleném procesu neprojde kontrolou „bez mutanta“
   (dnes kód 2), test přeskočený při opakovaném spuštění po zahřátí, test vynechaný ze zahřátí, jehož
   samostatná kontrola neprojde. Místo ukončení běhu se test přeřadí a běh pokračuje; mutanti, které
   pokrývá, se dorozhodnou záložně.
3. **Podle uživatele:** volba pro vyjmenování testů nebo tříd (vzor) a volba „všechno záložně“.
4. **Celá sada automaticky:** když sdílený proces nejde vůbec postavit z důvodu na úrovni sady (rozšíření
   vyžadující pokrytí, rozšíření z PHAR, které nejde načíst), jde do záložního běhu všechno, s hláškou.

Co zůstává odmítnuté kódem 3: nepodporovaná hlavní verze PHPUnit, chybějící `pcntl`, neplatná konfigurace.

### 4.4 Záznam

- Záložní testy se v záznamovém běhu pustí záložně se záznamovou variantou kódu; zaváděcí soubor na konci
  procesu (i v potomcích PHPUnit) zapíše, které mutanty proces navštívil, do souboru podle pid. Záznam se
  sloučí do `recording.json` ve stejném tvaru jako dnes: test → navštívení mutanti, čas.
- Zrnitost: jeden proces na test, aby pokrytí bylo po testech jako ve sdíleném procesu. Je to drahé jen
  úměrně počtu záložních testů. Při „všechno záložně“ na velké sadě je to pomalé; hláška to řekne a nabídne
  hrubší zrnitost po třídách (volba), kde mutanta pokrývá celá třída.
- Baseline: záložní test, který bez mutanta neprojde, shodí běh kódem 2 jako dnes.

### 4.5 Rozhodování mutanta

Pro mutanta s testy obojího druhu: nejdřív testy sdíleného procesu v potomkovi (jako dnes); `killed`,
`timeout` a `error` jsou konečné. Jen když vyjde `escaped`, pustí se jeho záložní testy, třída po třídě,
do prvního selhání. Mutant jen se záložními testy jde rovnou záložně. Opakování vypršených mutantů platí
pro záložní běh stejně.

### 4.6 Co uvidí uživatel

- Na začátku fáze mutací řádek: kolik testů běží záložně a proč (počty podle důvodu), s volbou pro výpis.
- Ve výsledném souhrnu: kolik mutantů bylo rozhodnuto záložně.
- `results.json` a formáty zpráv se nemění; důvody jsou ve zvláštním souboru v pracovním adresáři.
- README: co jde záložně, co to stojí, jak si výběr upravit.

## 5. Ověření

- Fixture pro každý důvod z kap. 4.3 (izolace procesu u testu, u třídy, pro celou sadu; PHPT; test
  neprojde podruhé; rozšíření): stavy mutantů se rovnají stavům, které dá Infection 0.35.16 na stejném
  fixture (spočteno jednou a zapsáno v testu).
- Fixture s rozšířením, které poslouchá události běhu a mění chování testů (po vzoru rozšíření pro
  databázové transakce): testy procházejí ve sdíleném procesu jen tehdy, když rozšíření dostalo
  `TestRunner\Started`.
- Stejný fixture pustit jednou sdíleně a jednou s „všechno záložně“: stejné stavy všech mutantů.
- Mutant, který rozbije zaváděcí soubor nebo bootstrap v záložním běhu, vyjde jako `killed`/`error` podle
  stejných pravidel jako ve sdíleném procesu, ne jako chyba nástroje.
- Matice PHPUnit 10.5–13 pro všechno výše.
- Měření na klivo-cms (kopie): sdílený běh se nezpomalí (žádný test tam záložně nejde); „všechno záložně“
  na modulu Automations proti Infection na stejném modulu – očekávání: ne pomalejší než Infection.

## 6. Pořadí

1. Pokus: zaváděcí soubor v potomcích PHPUnit (rozhoduje o kap. 4.2).
2. Rozšíření ve sdíleném procesu a události běhu.
3. Záložní běh jednoho mutanta a jeho výsledek (bez plánování).
4. Záložní záznam a sloučení.
5. Plánování: výběr záložních testů předem, rozhodování mutanta, souběh, limity.
6. Přeřazení za běhu místo ukončení.
7. Volby, výstup, README.
8. Měření.

## 7. Ponecháno na staviteli

- Jména voleb, proměnných prostředí a souborů.
- Přesné znění hlášek (anglicky).
- Jak se sestaví `--filter` pro přesný výběr testů a datových sad na jednotlivých verzích PHPUnit.

## 8. Otevřené otázky pro uživatele

- Zrnitost záložního záznamu při „všechno záložně“: výchozí po testech (přesné, pomalé), nebo po třídách
  (hrubší, rychlejší)? Návrh: po testech, s hláškou a volbou.
