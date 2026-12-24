# Benchmark: php-strain vs. Infection na acme-cms (prosinec 2026)

První běh php-strain na skutečném projektu. Projekt je soukromý; `acme-cms` je zástupné jméno. Měřeno na izolované kopii acme-cms (bez `.env`),
nástroje skripty v `bench/` (`run.sh`, `compare.php`, `phases.php`).

## Podmínky

- Stroj: Apple M4, 10 jader. Docker Desktop 29.7.2, VM s 10 CPU a 9,7 GiB paměti.
- Na stejném Dockeru po celou dobu běžely cizí kontejnery (jeden z nich trvale kolem 86 % jednoho
  jádra), load average 4–6. Časy jsou proto zatížené šumem a spíš pesimistické pro oba nástroje.
- Obrazy (`bench/Dockerfile`) nad obrazem projektu, všude PHP 8.4 ZTS a PHPUnit 11.5.53:
  - `strain-bench`: Xdebug načtený, ale bez zapnutého režimu (`xdebug.mode=off` v ini,
    `xdebug_info('mode')` je prázdné);
  - `strain-bench-pcov` (`PCOV=1`): navíc PCOV, vypnutý (`pcov.enabled=0`), Xdebug zůstává;
  - `strain-bench-pcov-noxdebug` (`PCOV=1 XDEBUG=0`): PCOV vypnutý, Xdebug vůbec nenačtený
    (soubory ini, které ho načítají, jsou v odvozeném obrazu smazané).
- Co je načtené v procesech Infection s mutanty, ověřené za běhu na živém procesu `phpunit`
  s mutantem (příkaz z `/proc/<pid>/cmdline`, prostředí z `/proc/<pid>/environ`, PHP spuštěné
  se stejným prostředím):
  - `strain-bench`, `XDEBUG_MODE=coverage`: Infection se přes XdebugHandler restartuje s dočasným
    `php.ini` (`PHPRC=/tmp/…`, prázdný `PHP_INI_SCAN_DIR`), kde je `zend_extension=xdebug`
    zakomentované, a to prostředí dostávají i procesy s mutanty: **Xdebug v nich načtený není**
    (`extension_loaded('xdebug') === false`), načtený je jen v úvodním běhu s pokrytím;
  - `strain-bench-pcov`, `XDEBUG_MODE=off`: Infection se nerestartuje (všech šest logů hlásí
    „You are running Infection with Xdebug enabled“), takže **Xdebug je načtený (mode off)
    v hlavním procesu i ve všech procesech s mutantech**; jeho režii jsem zvlášť neměřil;
  - `strain-bench-pcov-noxdebug`: příkaz procesu s mutantem je
    `php -d memory_limit=60M vendor/bin/phpunit --configuration …`, v prostředí není `PHPRC`,
    `PHP_INI_SCAN_DIR` ani `XDEBUG_*`; PHP se stejným prostředím hlásí Xdebug nenačtený, PCOV
    načtený s `pcov.enabled=0`. Žádný log tohoto nastavení nehlásí Xdebug.
- Úvodní běh s pokrytím na Automations samostatně: s Xdebugem 1,70 s, s PCOV 0,76 s, bez pokrytí
  0,40 s.
- Infection 0.35.16 (phar), s `--with-uncovered`, aby vypsal i nepokryté mutanty; bez něj nebyl
  rychlejší (Automations: 154,68 s s 1 procesem, 63,55 s s 9 procesy).
- Každý běh v čerstvém kontejneru: kopie projektu připojená jen pro čtení, `temp/`, `log/`
  a pracovní složky obou nástrojů v tmpfs. php-strain vždy se studenou cache, čas Infection
  zahrnuje jeho úvodní běh s pokrytím. Čas je měřený uvnitř kontejneru (celková doba procesu).
- Oba nástroje s `-d memory_limit=-1` (`PHP_ARGS` v `run.sh`).
- Tři běhy na nástroj, střídavě, hlásí se medián. Výjimkou je Infection na celé sadě (viz níže).
- Konfigurace pro benchmark (vlastní `phpunit.xml` s `failOnRisky`/`failOnWarning`, `infection.json5`
  s `@default` mutátory a `tmpDir` mimo projekt) leží mimo repozitář.

## Modul Automations

Zdroj `src/Automations`, testy `tests/Unit/Automations`, profil `@default`. Zrychlení je zaokrouhlené
dolů.

Hlavní čísla: Infection v nejvýhodnějším nastavení – obraz `strain-bench-pcov-noxdebug`, pokrytí
přes PCOV jen v úvodním běhu (`--initial-tests-php-options="-d pcov.enabled=1"`), v procesech
s mutanty ani Xdebug, ani zapnutý PCOV. Měřeno s `INFECTION_XDEBUG_MODE=off`; bez nainstalovaného
Xdebugu na režimu nezáleží: proměnnou `XDEBUG_MODE` čte jen Xdebug a XdebugHandler Infection
restartuje jen při načteném Xdebugu – ověřovací běh na živém procesu (viz Podmínky) byl spuštěný
bez `XDEBUG_MODE` vůbec a proces s mutantem měl totéž: žádný `PHPRC`, Xdebug nenačtený, PCOV vypnutý.
Oba nástroje měřené střídavě hned po sobě, `run.sh` celý (všech 12 běhů skončilo s exit 0; `run.sh`
teď medián s neúspěšným během odmítne).

Po levnějším záznamu a rychlejším startu (22. 12. 2026, commit `e8fc879`; stejné nastavení
Infection i postup, `run.sh` celý, všech 12 běhů s exit 0; Infection se nezměnil, přeměřený je ve
stejném sezení, aby oba nástroje viděly stejný stav stroje):

| procesů | Infection (běhy) | Infection medián | php-strain (běhy) | php-strain medián | zrychlení |
|---|---|---|---|---|---|
| 1 | 131,18 / 131,22 / 130,69 s | 131,18 s | 6,33 / 7,44 / 6,08 s | 6,33 s | **20,7×** |
| 9 | 56,14 / 56,20 / 56,16 s | 56,16 s | 3,50 / 3,53 / 3,59 s | 3,53 s | **15,9×** |

Na Automations záznam ani start fáze mutací skoro nic nestojí (záznam 0,3 s, do prvního výsledku
0,2 s), takže změna tu nemá co zrychlit; rozdíly proti staršímu řádku jsou v rozptylu běhů.
Infection měl tentokrát malý rozptyl (130,7–131,2 s proti 137–174 s), php-strain s 1 procesem 6,08–7,44 s proti
6,53–7,08 s. Přepočteno na spuštěný mutant (1369 forků proti 1578 procesům Infection, stejné počty
jako dřív) asi **18,0×** (1 proces) a **13,8×** (9 procesů). Shoda stavů s Infection zůstává
**100,00 %** (2161 z 2161) při 1 i 9 procesech, stejné počty párů ve všech třech krocích, 44
`PublicVisibility` jen v php-strain jako dřív; `--check-warm` 0 rozdílů (viz níže).

Starší řádek, po opravách z finální revize (commit `037752a`):

| procesů | Infection (běhy) | Infection medián | php-strain (běhy) | php-strain medián | zrychlení |
|---|---|---|---|---|---|
| 1 | 174,44 / 144,96 / 137,27 s | 144,96 s | 7,08 / 7,08 / 6,53 s | 7,08 s | 20,4× |
| 9 | 59,64 / 57,18 / 55,77 s | 57,18 s | 3,70 / 3,48 / 3,52 s | 3,52 s | 16,2× |

Před opravami z finální revize (stejné nastavení; u 1 procesu doběhly všechny tři dvojice běhů, ale
závěrečný krok `run.sh` selhal, protože jsem skript upravil za běhu, a medián je spočítaný
z uložených souborů `.times`):

| procesů | Infection (běhy) | Infection medián | php-strain (běhy) | php-strain medián | zrychlení |
|---|---|---|---|---|---|
| 1 | 127,43 / 128,21 / 129,05 s | 128,21 s | 7,42 / 7,36 / 6,37 s | 7,36 s | 17,4× |
| 9 | 56,31 / 56,62 / 56,73 s | 56,62 s | 3,50 / 3,50 / 3,56 s | 3,50 s | 16,1× |

Nárůst při 1 procesu (17,4× → 20,4×) není zrychlení php-strain: Infection měl tentokrát velký
rozptyl (137–174 s proti 127–129 s předtím), php-strain se změnil jen o 0,28 s. S mediánem
Infection z dřívějšího měření by to bylo 18,1×. Při 9 procesech se oba nástroje drží v šumu.

**Zrychlení srovnává nestejnou práci.** Infection spouští procesy pro 1578 pokrytých mutantů
(1104 zabitých + 474 přeživších z 2409, pokrytí 65,50 %); php-strain jich forkuje 1369
(`bench/phases.php`, samostatný běh) a 248 mutantů Infection přeskočí jako `unsupported`
(před opravami 1375 a 242). Přepočteno na spuštěný mutant je zrychlení po opravách asi
**17,7×** (1 proces) a **14,0×** (9 procesů), před opravami 15,1× a 14,0×. I tak je cíl ≥ 8×
splněný.

Vedlejší řádky (dřívější měření před opravami z finální revize, oba nástroje také střídavě):

| nastavení Infection | procesů | Infection medián | php-strain medián | zrychlení |
|---|---|---|---|---|
| `strain-bench-pcov`, `XDEBUG_MODE=off`: pokrytí přes PCOV, Xdebug načtený (mode off) ve všech procesech | 1 | 128,22 s (126,83 / 128,22 / 128,85) | 7,50 s (6,17 / 7,93 / 7,50) | 17,0× |
| totéž | 9 | 57,15 s (56,26 / 57,15 / 57,15) | 3,50 s (3,54 / 3,50 / 3,42) | 16,3× |
| `strain-bench`, `XDEBUG_MODE=coverage`: pokrytí přes Xdebug, procesy s mutanty bez Xdebugu | 1 | 132,25 s (133,07 / 132,25 / 131,76) | 7,13 s (7,13 / 6,75 / 8,30) | 18,5× |
| totéž | 9 | 58,25 s (58,52 / 58,25 / 57,33) | 3,45 s (3,55 / 3,44 / 3,45) | 16,8× |

Cíl ≥ 8× je splněný při obou počtech procesů i v nastavení nejvýhodnějším pro Infection.
V měření před opravami se mezi nastaveními medián Infection liší jen o pár sekund: při 1 procesu o 4,04 s mezi
Xdebugem a PCOV bez Xdebugu, při 9 procesech o 1,63 s. Úvodní běh trvá 1–2 s a zbytek času
jdou procesy s mutanty; načtený, ale vypnutý Xdebug v nich v rámci šumu měřitelně nebrzdí
(PCOV s Xdebugem 128,22 s a 57,15 s proti 128,21 s a 56,62 s bez něj).

Rozpad php-strain (`bench/phases.php`, samostatný běh před opravami z finální revize; po nich
jeden běh s 1 procesem: kompilace 1,63 s, záznam 0,23 s, mutace 4,00 s s 1369 spuštěnými
mutanty, z toho 0,24 s do prvního výsledku, celkem 5,86 s):

| fáze | 1 proces | 9 procesů |
|---|---|---|
| kompilace (65 souborů, 2453 mutantů) | 1,64 s | 1,71 s |
| záznamový běh (299 testů, 0,09 s v testech) | 0,22 s | 0,21 s |
| mutace (1375 spuštěných mutantů) | 6,45 s | 1,37 s |
| – z toho do prvního výsledku (zahřátí, přestavba, první mutant) | 0,18 s | 0,18 s |
| – forky a testy (součet pokrývajících testů dle záznamu 2,11 s) | 6,26 s | 1,19 s |
| celkem | 8,30 s | 3,29 s |

Samostatný běh se od mediánu výše liší šumem (1 proces 8,30 s proti 7,13 s).

### Shoda s Infection

Mutant se páruje podle souboru, řádku, mutátoru a diffu; dva mutanty jsou společné jen tehdy,
když jejich diffy ukazují stejnou mutaci. Podle pořadí v reportu se nepáruje nic (první verze
`compare.php` to dělala u mutantů se stejným souborem, řádkem a mutátorem, jejichž diffy se
lišily, a nevypisovala, kolik takových párů bylo – na Automations jich bylo 688, takže čísla
z té verze nebyla doložená). Nástroje tisknou diffy různě (Infection přetiskne celý soubor
a ukazuje kontext, php-strain ukazuje zdroj mutovaného uzlu proti jeho vytištěné mutaci), proto
se páruje ve třech krocích popsaných v `bench/README.md`; počet párů z každého kroku:

| krok párování (včetně `unsupported`) | párů |
|---|---|
| shodný diff (přidané a odebrané řádky, sjednocené mezery) | 1721 |
| stejná změna tokenů ve slučitelném kontextu | 594 |
| totéž bez závorek a s literály podle hodnoty | 94 |

Výsledek po opravách z finální revize (stejný při 1 i 9 procesech; řádek s Xdebugem je z měření
před opravami, kdy společných mutantů bylo 2167 a přeskočených 242):

| | počet |
|---|---|
| mutanty jen v Infection | 0 |
| mutanty jen v php-strain | 44 (všechny `unsupported`, nepočítají se) |
| společné mutanty | 2161 |
| mutanty Infection, které php-strain přeskočil jako `unsupported` | 248 |
| vygenerováno z mutantů Infection, které nejsou `unsupported` | **100,00 %** |
| shoda stavu na společných mutantech, Infection s PCOV bez Xdebugu | **100,00 %** (2161 z 2161) |
| totéž před opravami, Infection s PCOV (s Xdebugem i bez) | 100,00 % (2167 z 2167) |
| totéž před opravami, Infection s Xdebugem | 99,91 % (2165 z 2167) |

Kontrola párování: v kroku 1 nemá žádné místo (soubor, řádek, mutátor) stejný diff víckrát
na kterékoli straně a kroky 2 a 3 párují jen jediného kandidáta, takže každý z 2409 párů je
jednoznačný. Všech 688 párů z kroků 2 a 3 má na obou stranách stejný stav; oba rozdíly při
Xdebugu níže jsou páry z kroku 1 (shodný diff).

Skóre (z `stats` JSON reportu, 9 procesů; Infection před opravami i po nich stejné): Infection s pokrytím přes Xdebug MSI 45,83 %, pokrytí
65,42 %, covered MSI 70,05 %; Infection s PCOV bez Xdebugu MSI 45,83 %, pokrytí 65,50 %, covered MSI
69,96 % (liší se jen dvěma mutanty z rozdílu 1 níže; obojí 2409 mutantů včetně těch,
které php-strain neumí). php-strain po opravách MSI 44,10 %, pokrytí 64,97 %, covered MSI 67,88 %
(2161 počítaných mutantů; před opravami 44,07 %, 65,07 %, 67,73 % z 2167). Rozdíl ve skóre jde
celý na vrub 248 `unsupported` mutantů, které Infection počítá a php-strain ne.

Vysvětlení všech rozdílů:

1. Jen při pokrytí přes Xdebug: `src/Automations/Executor/GraphExecutor.php:1068 Identical
   uncovered→escaped` a `:1069 NotIdentical uncovered→escaped`. Podmínka `if` přes několik řádků,
   kterou testy vyhodnotí jen do prvního operandu (zkrácené vyhodnocení). Infection bere pokrytí po
   řádcích a Xdebug nevyhodnocené řádky podmínky nehlásí jako pokryté, takže mutanty na nich jsou
   `uncovered`. PCOV tyto řádky hlásí jako pokryté a Infection pak dává `escaped` – stejně jako
   php-strain, který ve srovnávacím režimu sonduje po příkazech (příkaz `if` proběhl, mutant nebyl
   zasažen). V přesném režimu (`--precise`) dává php-strain `uncovered` jako Infection s Xdebugem.
   Rozdíl tedy závisí na ovladači pokrytí Infection, ne na chybě php-strain.
2. 44× `PublicVisibility` jen v php-strain. Infection nemutuje viditelnost metod, které
   implementují metodu rozhraní nebo předka; zjišťuje to reflexí tříd projektu. Kompilátor
   php-strain třídy projektu nenačítá (běží bez autoloadu projektu), takže tyto mutanty vytvoří.
   Protože `PublicVisibility` zatím neumí přepínačem zapsat, končí jako `unsupported` a do
   výsledku se nepočítají. Cíl „žádné navíc“ je tedy splněný jen s výhradou: php-strain těchto
   44 mutantů vytváří, jen je nespouští ani nepočítá; až plán 2 přidá
   přepínač pro viditelnost, bude kompilátor potřebovat reflexi projektu (nebo vlastní hierarchii
   tříd), jinak vzniknou mutanty navíc.

Dva rozdíly ve stavech, které na Automations nenastaly, ale obecně nastat mohou:

- **Fatální chyba.** Mutant, po kterém PHP skončí fatální chybou (např. nekonečná rekurze
  narazí na paměť), je v php-strain `killed`, v Infection `error`. Oba nástroje ho odhalí;
  Infection ho jen počítá do jiné kolonky (`TestFrameworkMutantExecutionResultFactory`
  v Infection 0.35.16, ř. 110–125), takže se pak liší stav páru, ne skóre MSI.
- **Shutdown PHP.** Potomci s mutanty končí bez shutdownu PHP (oprava 2 níže), takže se
  v nich nevolají destruktory objektů žijících do konce procesu ani funkce z
  `register_shutdown_function`. Mutant, který rozbije jen takový destruktor nebo shutdown
  funkci, tedy v php-strain přežije (`escaped`), i když by ho test pod Infection zabil.

`unsupported` v Automations: 292 (270 tvar, 22 konstantní kontext; před opravami 286, 264 tvar).
Z mutantů, které vytvořil i Infection (248): PublicVisibility 134, ArrayItem 52, SpreadOneItem 15,
SpreadRemoval 15, DecrementInteger 10, IncrementInteger 10, ElseIfNegation 2, NullSafeMethodCall 2,
UnwrapArrayMerge 2, MBString 2, UnwrapTrim 1, UnwrapArrayValues 1, TrueValue 1, FalseValue 1.
Šest posledně přidaných (`UnwrapArrayMerge`, `MBString`, `UnwrapTrim`, `UnwrapArrayValues`) je
cena opravy parametrů předávaných odkazem: výsledek volání předaný jako argument metody už
php-strain do přepínače nebalí, protože neví, zda metoda parametr nebere odkazem (přepínač by
z argumentu udělal výraz a PHP by pak hodilo `Error`). Jde o
`src/Automations/Ai/AiNodeRunner.php:70`, `Executor/ExpressionEvaluator.php:139`,
`NodeExecutors/CustomApiCallNodeExecutor.php:90` (2×) a `NodeExecutors/SendEmailNodeExecutor.php:110`
a `:114`. Infection je vyhodnotil mimo jiné takto: PublicVisibility 93 zabito, 2 přežily,
39 nepokryto; ArrayItem 14 zabito, 14 přežilo, 24 nepokryto.

### `--check-warm`

`bin/strain --check-warm` na Automations (před opravami i po nich, 9 procesů; znovu po levnějším
záznamu a rychlejším startu, commit `e8fc879`, jeden běh): „Warm and cold runs agree on every
mutant.“, exit 0. **0 rozdílů.**

Od chvíle, kdy zahřátí vynechává pomalé testy (úkol 5), `--check-warm` nepozná skrytou závislost
na pořadí mezi vynechanými testy: teplý i studený běh ji vyhodnotí stejně špatně. Od 23. 12. 2026
(`d47585f`) to zachytí kontrola každého vynechaného testu zvlášť a běh skončí kódem 2 (viz
„Kontrola vynechaných testů: výsledek“); `--check-warm` na tom nezávisí.

## Celá unit sada

Měřeno před opravami z finální revize a po nich neopakováno; php-strain přeměřený po levnějším
záznamu a rychlejším startu je v oddílu „Levnější záznam a rychlejší start: výsledek“ níže.

Zdroj `src`, testsuite `Unit`. V kopii bez prostředí (databáze, `.env`, kontejner služeb) padá
26 testů ze 7 souborů; tyto soubory (28 testů) jsou vyřazené vlastním `phpunit.xml` benchmarku.
Zbývá 7038 testů, které v kontejneru projdou za 117 s (3 přeskočené).

| | Infection | php-strain |
|---|---|---|
| čas (9 procesů) | **nedoběhl** ani jednou, viz níže | 1390,44 s (1390,44 / 1386,27 / 1390,87) |
| mutantů | neznámo | 77 489 vytvořeno, 68 195 počítáno, 9291 `unsupported`, 3 mimo dosah |
| skóre | – | MSI 38,99 %, pokrytí 56,94 %, covered MSI 68,47 % |

**Nález: cíl zrychlení ≥ 5× na celé sadě není prokázaný; doložená dolní mez je 1,69×**
(2356,94 s / 1390,44 s). Infection na celé sadě v tomto prostředí nedoběhl:

| běh Infection | konec | výsledků v průběhovém výpisu | z toho `U` (nepokryté, bez procesu) | spuštěných mutantů (`.`, `M`, `T`, `E`) |
|---|---|---|---|---|
| 1 (`memory_limit` 512 MiB) | po 2604,61 s: „Allowed memory size of 536870912 bytes exhausted“ v hlavním procesu | 17 391 | 11 329 | 6 062 |
| 2 (`memory_limit=-1`) | po 2356,94 s s exit 9 (proces zabitý signálem, nejspíš OOM killerem VM s 9,7 GiB) | 13 285 | 9 610 | 3 675 |

Čísla výsledků jsou znaky průběhového výpisu Infection v logu (jeden znak na hotový mutant,
`U` znamená nepokrytý mutant, pro který se žádný proces nespouští). Celkový počet mutantů Infection
nevypsal, protože je generuje průběžně. Běh 1 běžel bez souběžné zátěže z mé strany (skončil
v 07:11:30, souběh s php-strain nastal až potom – ten běh Infection jsem zastavil a nehlásím ho
a souběžný běh php-strain 1545 s jsem zahodil). Běh 2 běžel sám.

Délka úvodního běhu s pokrytím: v běhu 1 ukazoval `ps` v kontejneru proces úvodního běhu PHPUnit
ještě v čase 37:45 od startu a při další kontrole asi o 3 minuty později už běžely procesy
s mutanty; do pádu ve 43:25 tak na fázi mutací zbylo nejvýš 5:40 minut (6 062 spuštěných
mutantů, s 9 procesy asi 18 za sekundu). V běhu 2 log ve 26. minutě ještě hlásil
„Running initial tests“; přesnější čas nemám. Úvodní běh v běhu 1 sám trval déle než celý běh
php-strain, ale protože Infection nedoběhl, jeho celkový čas neznám a vyšší zrychlení než 1,69×
netvrdím. JSON report Infection neexistuje, takže srovnání mutant po mutantu na celé sadě nebylo
možné; srovnání stojí jen na Automations.

Rozpad php-strain (`bench/phases.php`, samostatný běh, 9 procesů):

| fáze | čas |
|---|---|
| kompilace (1642 souborů, 77 489 mutantů) | 45,52 s |
| záznamový běh (7038 testů, jeden proces) | 633,98 s (632,68 s v testech) |
| mutace (38 212 spuštěných mutantů, 9 procesů) | 679,48 s |
| – z toho do prvního výsledku (zahřátí, přestavba, první mutant) | 189,07 s |
| – forky a testy | 490,40 s |
| celkem | 1358,98 s |

Kam jde čas php-strain na celé sadě:

- Záznamový běh (jeden proces) trvá 633,98 s proti 117 s čisté sady, tedy 5,4×. Téměř celé
  zpomalení dělají dvě třídy, které procházejí celý prostor vstupů stavitele webu:
  `Tests\Unit\Build\SkeletonInvariantsTest` (416 s proti 70 s) a
  `Tests\Unit\Build\Specs\OnePageInvariantsTest` (215 s proti 42 s). Záznamová varianta volá
  `M::hit`/`M::probe` na každém místě mutace a v každém příkazu, v horkých smyčkách to stojí
  kolem 6× čas. Ostatní testy se zpomalují zanedbatelně. Záznam běží v jednom procesu, takže
  při 9 procesech tvoří skoro polovinu celkového času. Není to chyba jedné komponenty, ale
  vlastnost návrhu (záznam voláním statické metody, jeden proces); vstup pro plán 2.
- Stejné dvě třídy pokrývají 908 mutantů; jejich testy trvají déle než strop časového limitu
  (10 s), takže každý z nich čeká na limit. Stejně se chová Infection (`min(5 + 5·t, 10)`).
- Do prvního výsledku fáze mutací uběhne 189 s (zahřátí v procesu, který pak forkuje);
  na Automations je to 0,18 s. Tehdy jsem příčinu nerozebíral; rozpad z pozdějšího pokusu je
  v oddílu „Výchozí stav pro levnější záznam“ níže. Vstup pro plán 2.

## Výchozí stav pro levnější záznam a dvě pozorování z pokusu (22. 12. 2026)

Výchozí stav pro práci podle `docs/superpowers/specs/2026-12-22-levnejsi-zaznam-a-start-design.md`:
kód `main` (2509129, v `src/` a `bin/` beze změny i v 8c9f5dd), obraz `strain-bench-pcov-noxdebug`,
`bench/phases.php` s 9 procesy, každý běh v novém kontejneru, běhy po sobě. Uložené
`manifest.json`, `recording.json`, `results.json` a `phases.txt` jsou v
`/private/tmp/claude-501/s/983026788199/scratchpad/bench-copy/baseline-main/` (`automations/`,
`unit-1/`, `unit-2/`). Na Dockeru běžely cizí kontejnery jako dřív.

| fáze | Automations | celá sada, běh 1 | celá sada, běh 2 |
|---|---|---|---|
| kompilace | 1,66 s (65 souborů, 2453 mutantů) | 43,92 s (1642 souborů, 77 489 mutantů) | 47,88 s |
| záznam | 0,30 s (299 testů) | 638,61 s (7038 testů, 637,18 s v testech) | 633,13 s (631,71 s v testech) |
| mutace (spuštěno 1369 / 38 106 mutantů) | 1,34 s | 862,63 s | 895,14 s |
| – do prvního výsledku | 0,20 s | 375,37 s | 379,75 s |
| – forky a testy po něm | 1,15 s | 487,26 s | 515,39 s |
| celkem | 3,30 s | 1545,16 s | 1576,15 s |

Do prvního výsledku je to proti dřívějším 189 s dvojnásobek. Na výchozím stavu to rozepsané
není (`phases.php` měří jen čas do prvního výsledku). Domněnka: přibyl nulový mutant, který znovu
pouští všechny vybrané testy včetně obou tříd s invarianty. Podporuje ji rozpad z pokusu,
naměřený na větvi `spike/record-cost` s přidaným měřením času, ne na výchozím stavu (dva běhy,
9 procesů; `/private/tmp/claude-501/s/983026788199/scratchpad/spike-record-cost.md`, část B):
zahřátí 201,8 / 188,7 s, z toho `SkeletonInvariantsTest` 117,7 / 115,8 s a
`OnePageInvariantsTest` 72,5 / 62,7 s; dítě nulového mutanta 190,9 / 186,9 s; vše ostatní
do prvního výsledku pod 3 s.

`php bench/same-run.php unit-1 unit-2`: body testů, body mimo testy i plán (s `--precise` i bez)
jsou totožné, liší se stav jednoho mutanta (`76349472 killed→timeout`, viz níže). S
`--ignore=76349472` vychází totožnost.

### Pozorování 1: úsek asi 246 s skoro bez výsledků

V pokusu (`/private/tmp/claude-501/s/983026788199/scratchpad/spike/out/mutate-local-needed-benchcfg-unit-1.log`) přicházelo po 5000 výsledcích za
41, 45, **247**, 40, 46, 34 a 55 s; pomalý je úsek 10 000–15 000. Děti se spouštějí v pořadí plánu,
takže pořadí výsledků odpovídá pořadí v `toRun` (±9). Rozpad podle pořadí v plánu (alarm dítěte je
`max(1, ceil(timeout))` s):

| pozice v plánu | `timeout` (pokus, běh 1) | součet alarmů / 9 | `timeout` (výchozí stav, běh 1) | součet alarmů / 9 |
|---|---|---|---|---|
| 0–4999 | 11 | 4,2 s | 9 | 3,8 s |
| 5000–9999 | 27 | 18,7 s | 27 | 19,1 s |
| **10 000–14 999** | **198** | **215,2 s** | **197** | **215,3 s** |
| 15 000–38 105 | 18 | 4,0 s | 18 | 4,0 s |

Domněnka „254 × 10 s / 9 procesů“ platí v podstatě, ne v číslech: ne všech 254 mutantů čeká
10 s a ne všichni leží v úseku. Ve výchozím stavu skončilo `timeout` 251 mutantů, z toho 209 se
stropem 10 s; 208 z nich pokrývá `SkeletonInvariantsTest` (3 testy, v záznamu 418 s) nebo
`OnePageInvariantsTest` (5 testů, 206 s), tedy testy daleko nad stropem. Zbylých 42 má limit
1,00–7,28 s (součet 50 s). V úseku 10 000–15 000 leží 197 timeoutů se součtem alarmů 1938 s, na
9 procesů 215 s; úsek trval o asi 200 s déle než ostatní (247 s proti průměrným 44 s).
Čekání na limit tedy úsek vysvětluje. Neopravuje se (Infection s `min(5 + 5·t, 10)` čeká stejně);
patří do seznamu pro další plán (např. dřívější rozhodnutí u mutantů pokrytých jen testy nad
stropem).

### Pozorování 2: stavy, které se mezi běhy liší

Ze dvou běhů pokusu (`/private/tmp/claude-501/s/983026788199/scratchpad/spike/out/results-local-needed-benchcfg-unit-{1,2}.json`) a dvou běhů
výchozího stavu se liší čtyři mutanti. Manifesty pokusu a výchozího stavu jsou shodné (id, soubor,
řádek, mutátor, stav, diff); záznam pokusu je ale rychlejší (jiná forma značek), takže limity pod
stropem tam vycházejí kratší.

| id | mutátor, místo | pokus 1 / 2 | výchozí 1 / 2 | limit (alarm) | příčina |
|---|---|---|---|---|---|
| 6619163 | UnwrapTrim, `src/Ai/Markdown/FrontMatterParser.php:33` | timeout / escaped | escaped / escaped | 1,48–1,49 s (2 s) | přechodné zdržení, viz níže |
| 6619171 | UnwrapTrim, `src/Ai/Markdown/FrontMatterParser.php:45` | timeout / escaped | escaped / escaped | 1,48–1,49 s (2 s) | totéž |
| 46202915 | ArrayItemRemoval, `src/Build/Variables/PaletteTradeClass.php:76` | timeout / timeout | killed / killed | pokus 1,98 s (2 s), výchozí 3,58 s (4 s) | limit podle rychlosti záznamu |
| 76349472 | UnwrapSubstr, `src/Pages/PluginPageTailResolver.php:73` | killed / killed | killed / **timeout** | 1,00 s (1 s) | závod paměťového limitu s alarmem |

Dva z nich (76349472, 46202915) jsou na hraně časového limitu a reprodukce to ukazuje; u nich
se chyba v php-strain nenašla. Další dva (6619163, 6619171) na hraně nejsou: dítě doběhne hluboko
pod alarmem. U nich šlo o jednorázové zdržení neznámé příčiny a závěr „chyba v php-strain
není“ stojí jen na tom, že se zdržení nereprodukuje. Reprodukce
(`/private/tmp/claude-501/s/983026788199/scratchpad/task1/repro/run.sh`: zkompiluje jen jeden soubor kódem `main`, zaznamená pokrývající
třídy a pustí mutanta samotného s `--jobs=1` se skutečným limitem a s limitem zvednutým):

- **76349472**: mutant vrací z `parentOf()` cestu beze změny, smyčka v `resolve()` (ř. 42–59) se
  nikdy nezastaví a mock repozitáře si ukládá volání, dokud nedojde `memory_limit` z
  `phpunit.xml` (1024 MiB). Dítě pak skončí fatální chybou, tedy `killed`. Samotné dítě s
  limitem zvednutým končí `killed` za 1,6 / 3,4 / 7,5 s při `memory_limit` 512 / 1024 / 2048 MiB
  (čas roste s limitem); se skutečným limitem 1 s končí třikrát ze tří `timeout`. V celé sadě
  zabírá rodič po zahřátí pravděpodobně víc paměti, takže dítě dojde k limitu rychleji; o výsledku
  rozhoduje závod mezi pamětí a alarmem 1 s: ve 3 ze 4 běhů vyhrála paměť.
- **46202915**: worker se samotným mutantem končí `killed` za 1,87–1,92 s včetně startu, zahřátí
  a nulového mutanta (4 ze 4 pokusů, s limitem i bez). S alarmem 4 s (záznam `main`) je to vždy `killed`, s alarmem 2 s (rychlejší
  záznam pokusu) těsně `timeout`. **Důsledek pro další úkoly:** zrychlený záznam zkrátí limity
  pod stropem, takže stavy mutantů na hraně se mohou změnit, aniž by se změnil plán.
- **6619163, 6619171**: samotné dítě doběhne `escaped` za zlomek sekundy (celý worker 0,59–0,69 s
  včetně startu, zahřátí a nulového mutanta, 12 ze 12 pokusů), daleko pod alarmem 2 s; `timeout` se objevil
  jen v běhu 1 pokusu u dvou sousedních mutantů, tedy nejspíš u dvou souběžných dětí zároveň.
  Příčinu toho zdržení (zátěž stroje, paměť VM) jsem nezjistil; nereprodukuje se.

Seznam pro `--ignore` při srovnání stavů celé sady s výchozím stavem:
`76349472,46202915,6619163,6619171`. U 76349472 a 46202915 je výjimka zdůvodněná hranou limitu,
u 6619163 a 6619171 je jen prozatímní: zmizí, pokud se příčina zdržení najde, a pokud se
zdržení objeví znovu, je potřeba je rozebrat.

## Levnější záznam a rychlejší start: výsledek (22. 12. 2026)

Kód `main` `e8fc879` (úkoly 2–6 podle
`docs/superpowers/specs/2026-12-22-levnejsi-zaznam-a-start-design.md`). Stejný postup jako u
výchozího stavu: obraz `strain-bench-pcov-noxdebug`, `bench/phases.php` s 9 procesy, každý běh
v novém kontejneru, běhy po sobě, nic dalšího z mé strany souběžně. Na Dockeru běžely cizí
kontejnery jako dřív (nejvytíženější kolem 3–4 % jednoho jádra), load average na začátku a konci
běhů 3,6–6,8 (většinu dělají samotné běhy s 9 procesy; u výchozího stavu zapsaný není). Uložené
výstupy jsou v `/private/tmp/claude-501/s/983026788199/scratchpad/bench-copy/task7/`.

### Co se změnilo a proč

- **Značky v záznamové variantě** (úkoly 2–4): místo volání `M::hit()`/`M::probe()` na každém
  místě mutace a v každém příkazu je to přímý zápis do pole `M::$r`; ve funkci se dvěma a více
  značkami přes místní odkaz na to pole, a značí se jen sondy, na které se odkazuje nějaký mutant.
  Volání statické metody v horkých smyčkách obou tříd s invarianty stálo kolem 6× čas čistého
  testu; teď je čas v testech záznamu 248,9 / 257,7 s, tedy asi 2,4× čisté sady z pokusu (105,7 s)
  a asi 2,1–2,2× čisté sady z prvního měření (117 s). Mutovaná varianta se nemění.
- **Zahřátí bez pomalých testů** (úkol 5): zahřívací běh v rodiči vynechá testy, které v záznamu
  trvaly přes 1 s, testy, které na nich závisejí, a všechny testy tříd s režií přes 1 s. Dřív
  zahřátí pouštělo i obě třídy s invarianty (v pokusu zahřátí 189–202 s).
- **Nulový mutant vedle mutantů** (úkol 6): kontrola, že bez aktivního mutanta všechny vybrané testy
  projdou, už neběží sama před prvním mutantem (v pokusu její dítě 187–191 s), ale zabere jeden
  z 9 procesů. Její selhání nebo překročení limitu ukončí běh (exit 2, žádné výsledky) i poté, co už mutanti doběhli,
  takže pro testy, které zahřátí spustí, kontrola po zahřátí podle úkolu 6 a jeho testů oslabená
  není (v tomto měření to zvlášť ověřené není; nulový mutant ve všech bězích prošel, jinak by běh
  skončil s exit 2). Pro testy, které zahřátí vynechá, je slabší: závisí-li takový test na jiném
  testu bez deklarace (`#[Depends]`/`@depends`), nulový mutant to nepozná a mutanti pokrytí jen
  tímto testem vyjdou `killed`, i když je nic nezabilo (zjištění závěrečné kontroly, viz
  „Pro další plán“). Celé unit sady acme-cms se to, pokud je změřeno, netýká: se stejnými limity
  bylo všech 77 489 stavů totožných s výchozím stavem. *Stav 23. 12. 2026:* opraveno, každý vynechaný
  test se ověří zvlášť (oddíl „Kontrola vynechaných testů: výsledek“).

### Celá unit sada, rozpad fází (9 procesů)

Dva běhy nového kódu proti dvěma během výchozího stavu, každý číslo z jednoho běhu (žádné mediány):

| fáze | výchozí, běh 1 | výchozí, běh 2 | nový, běh 1 | nový, běh 2 |
|---|---|---|---|---|
| kompilace (1642 souborů, 77 489 mutantů) | 43,92 s | 47,88 s | 45,14 s | 47,84 s |
| záznam (7038 testů) | 638,61 s (637,18 s v testech) | 633,13 s (631,71 s) | **250,23 s** (248,94 s) | **259,14 s** (257,67 s) |
| mutace (38 106 spuštěných mutantů) | 862,63 s | 895,14 s | 541,31 s | 542,22 s |
| – do prvního výsledku | 375,37 s | 379,75 s | **11,58 s** | **11,94 s** |
| – forky a testy po něm | 487,26 s | 515,39 s | 529,73 s | 530,28 s |
| celkem | 1545,16 s | 1576,15 s | **836,68 s** | **849,20 s** |

Celkový čas klesl asi o 46 % (z 1545–1576 s na 837–849 s), záznam o 59–61 %, čas do prvního výsledku
z asi 377 s na asi 12 s. Úsek „forky a testy po prvním výsledku“ je o 14–43 s delší. Nerozebíral
jsem proč; domněnka (neměřená): nulový mutant teď asi 190 s drží jeden z 9 procesů, což odpovídá
zhruba 21 s, a limity pod stropem jsou kratší (viz níže), což by naopak mělo čas zkracovat.

Pro srovnání z pokusu (`/private/tmp/claude-501/s/983026788199/scratchpad/spike-record-cost.md`,
dva běhy, jiný postup – samotný záznamový běh bez kompilace): čistá sada 105,7 s, nejlepší
varianta značek 246,8 s, mutovaná varianta 187,2 s. Nový záznam (250,2 / 259,1 s) tedy odpovídá
pokusu.

Na Automations (jeden běh, 9 procesů): kompilace 1,62 s, záznam 0,24 s, mutace 1,33 s, z toho
0,17 s do prvního výsledku, celkem 3,19 s (výchozí stav 1,66 / 0,30 / 1,34 / 0,20 / 3,30 s).

### Cíle

| cíl (design, oddíl 3) | výsledek |
|---|---|
| záznamový běh ≤ 300 s | **splněno**: 250,23 s a 259,14 s (dva běhy) |
| od startu fáze mutací do prvního výsledku ≤ 30 s | **splněno**: 11,58 s a 11,94 s (dva běhy) |
| celkový čas změřený vedle dnešních hodnot | 836,68 / 849,20 s proti 1545,16 / 1576,15 s |

### Stejná práce jako předtím

Ověřené přes `bench/same-run.php` proti výchozímu stavu (`baseline-main/automations`, u celé sady
`baseline-main/unit-1`; body testů, body mimo testy, plán s `--precise` i bez, stavy mutantů):

- **Automations**: totožné bez jakéhokoli `--ignore` (exit 0). Shoda s Infection 100,00 %,
  `--check-warm` 0 rozdílů (viz oddíl Automations).
- **Celá sada se stejnými limity**: aby se skutečné rozdíly neschovaly za mutanty na hraně limitu
  (limit je `min(10 s, 5 × (čas testů + režie tříd) + 1 s)` ze zaznamenaných časů a rychlejší záznam ho zkracuje),
  proběhl jeden ověřovací běh bez měření času: kompilace a záznam novým kódem, pak
  `bench/patch-times.php` přepsal v novém `recording.json` časy všech 7038 testů a 790 tříd
  hodnotami z `baseline-main/unit-1` (všechny klíče na obou stranách sedí) a teprve nad tím běžela
  fáze mutací. Výsledek: **totožné i bez `--ignore`** (exit 0), všech 77 489 stavů stejných.
- **Celá sada se skutečnými časy** (oba měřené běhy): plán i body totožné; s
  `--ignore=76349472,46202915,6619163,6619171` exit 0 v obou. Bez `--ignore` se v běhu 1 liší
  jeden mutant, v běhu 2 žádný:

| id | mutátor, místo | výchozí 1 | nový 1 | nový 2 | limit výchozí → nový 1 / nový 2 (alarm) | zařazení |
|---|---|---|---|---|---|---|
| 46202915 | ArrayItemRemoval, `src/Build/Variables/PaletteTradeClass.php:76` | killed | **timeout** | killed | 3,58 s (4 s) → 1,98 s (2 s) / 2,08 s (3 s) | hrana limitu |

  Je to mutant z pozorování 2: worker se samotným mutantem končí `killed` za 1,87–1,92 s včetně
  startu, zahřátí a nulového mutanta, a v obou bězích pokusu s alarmem 2 s skončil `timeout`.
  Teď s alarmem 2 s (běh 1) `timeout`, s alarmem 3 s (běh 2) a 4 s (ověřovací běh se stejnými
  limity jako výchozí stav) `killed`. Stav se tedy řídí alarmem, ne plánem.
- Sledovaní mutanti: 6619163 a 6619171 byli `escaped` ve všech třech bězích (limit 1,49 s ve
  výchozím stavu i v ověřovacím běhu, 1,46 s v běhu 1, 1,60 s v běhu 2; alarm vždy 2 s);
  zdržení z pokusu se neopakovalo. 76349472 byl `killed` ve všech třech (limit 1,00 s).
- Limity se skutečnými časy: z 38 106 spuštěných mutantů má kratší alarm 939 (běh 1) / 896 (běh 2),
  delší 26 / 27; na stropu 10 s je jich 920 / 937 místo 1313. Jiný stav než 46202915 z toho
  nevzešel.

### Pro další plán

- **Záznam ve více procesech.** Záznam běží v jednom procesu a i po zrychlení je to 250–259 s, asi
  30 % celkového času při 9 procesech.
- **Pamatování záznamu mezi běhy.** Při nezměněném kódu i testech by záznam nemusel běžet vůbec.
- **Mutovaná varianta asi 1,8× čistého kódu** (pokus: 187,2 s proti 105,7 s, dva běhy, záznamový
  běh nad mutovanými variantami). Děti s mutanty tak v horkém kódu běží pomaleji než čistý kód;
  kolik to dělá v celé fázi mutací, změřené není.
- **Mutanti čekající na strop limitu.** Mutanti pokrytí jen testy nad stropem 10 s (hlavně obě
  třídy s invarianty) čekají na alarm; ve výchozím stavu to byl úsek asi 200 s navíc (pozorování 1).
  Teď je na stropu 920–937 mutantů (dřív 1313); celkový počet `timeout` je 252 / 251 proti
  251 / 252 ve výchozím stavu. Kolik času ten úsek teď stojí, `phases.php` nerozepisuje.
- **Vynechané testy se skrytou závislostí na pořadí** (zjištění závěrečné kontroly, 22. 12. 2026).
  Test, který zahřátí vynechá (přes 1 s, nebo ve třídě s režií přes 1 s) a který bez deklarace
  (`#[Depends]`/`@depends`) spoléhá na stav po jiném testu, v dítěti mutanta selže bez přičinění
  mutanta; mutanti pokrytí jen jím vyjdou `killed`, i když je nic nezabilo. Kontrolní průchod to
  nevidí, protože spouští všechny vybrané testy po sobě v jednom procesu, a `--check-warm` také ne,
  protože teplý i studený běh teď dají totéž. Celé unit sady acme-cms se to, pokud je změřeno,
  netýká (se stejnými limity všechny stavy totožné). Kandidát na opravu, zatím nerozhodnutý:
  každý vynechaný test ověřit zvlášť ve vlastním procesu (s jeho deklarovanými závislostmi).
  *Stav 23. 12. 2026:* **opraveno** přesně takto (`d47585f`, oddíl „Kontrola vynechaných testů:
  výsledek“); bez ověření zůstává jen `--no-warm`.
- Mutanti na hraně limitu: rychlejší záznam zkrátil limity pod stropem, 46202915 se tím v jednom
  ze dvou běhů přehoupl na `timeout`. Pro srovnávání běhů je `bench/patch-times.php`; pro uživatele
  to znamená, že skóre mutanta těsně u limitu závisí na rychlosti záznamového běhu (stejně jako
  u Infection na rychlosti úvodního běhu).

Co změřené není: Infection na celé sadě (ne-cíl), rozpad času do prvního výsledku na zahřátí,
přestavbu a prvního mutanta (`phases.php` to nerozepisuje), příčina delšího úseku po prvním
výsledku, víc než dva běhy celé sady.

## Kontrola vynechaných testů: výsledek (23. 12. 2026)

Kód `main` `d47585f` podle `docs/superpowers/specs/2026-12-23-kontrola-vynechanych-testu-design.md`:
každý test, který zahřátí vynechá a nějaký mutant vybírá, se ověří sám v potomkovi bez aktivního mutanta,
tak jak ho pouštějí mutanti (s deklarovanými závislostmi); ostatní vybrané testy ověří jedna společná
kontrola (kontrola 0). Selhání kterékoli kontroly ukončí běh kódem 2 se jménem testu a bez výsledků.
Stejný postup jako 22. 12. (obraz `strain-bench-pcov-noxdebug`, 9 procesů, každý běh v novém kontejneru,
běhy po sobě). Navíc běžel vzorkovač procesů (`docker top` každých 5 s), v druhém měřeném běhu i vzorkovač
paměti a tlaku VM (`/proc/meminfo`, `/proc/pressure/*`, load average, každých 5 s, v malém vlastním
kontejneru); jejich režie změřená není. Výstupy:
`/private/tmp/claude-501/s/983026788199/scratchpad/bench-copy/task3-checks/`.

**Kontroly začínají společně na začátku fáze mutací.** Všechny kontroly jsou ve frontě před mutanty a běží
jich nanejvýš `jobs − 1` naráz, takže s 9 procesy jich na začátku fáze mutací naráz startuje až 8 a mutanti
mají jeden proces. Prvních asi 20 s je náraz: běží většina kontrol naráz (s testy po 14–28 s) právě ve
chvíli, kdy běží první mutanti v pořadí plánu. Nejdelší kontrola
(`SkeletonInvariantsTest::noPointOfTheSignalSpaceExhaustsARole`) pak drží jeden proces asi 125–134 s.

### Kolik kontrol běželo

Spočítáno funkcí `WarmUpPlan::checks` nad záznamem a plánem každého běhu, vzorkovačem potvrzeno jen zčásti
(viděl 7 z 8 a 8 z 10 potomků; vzorkuje po 5 s, kratší kontroly mu mohou uniknout):

- Měřené běhy (skutečné časy): zahřátí pouští 7031 z 7038 testů, vynechává 7 (`SkeletonInvariantsTest` 2,
  `OnePageInvariantsTest` 5), tedy **8 kontrol**. Vzorkovač v běhu 1 ukázal 2 s po startu fáze mutací
  7 potomků starých 3–4 s vedle jednoho mutanta (osmá, nejkratší kontrola už skončila), s dobami života
  asi 125, 24, 19, 19, 19, 14 a pod 9 s.
- Ověřovací běhy nad záznamem výchozího stavu (pomalejší časy): vynechává 9 testů (navíc dva těsně nad
  1 s), tedy **10 kontrol**; vzorkovač ukázal 8 souběžně startujících potomků.
- Všechny běhy skončily kódem 0, kontroly tedy prošly (běh neskončí, dokud je nějaká kontrola otevřená,
  a selhání dá kód 2).

### Ověření stejné práce: jen fáze mutací nad záznamem výchozího stavu

Ověřovací běh se stejnými limity podle 22. 12. (nový záznam, pak `bench/patch-times.php`) tentokrát totožný
nevyšel, protože **záznam sady acme-cms závisí na denní době** (viz níže). Tato změna kód záznamu
nemění, proto ověření běželo jen jako fáze mutací: kompilace kódem `d47585f`, porovnání manifestu s
výchozím stavem (všech 77 489 záznamů mutantů ve všech polích totožných, 1642 souborů), pak
`strain-worker mutate` s 9 procesy přímo nad `baseline-main/unit-1/recording.json`. Plán i limity jsou
tím totožné s výchozím stavem a měnit se může jen to, co tato změna dělá.

`bench/same-run.php baseline-main/unit-1 <běh>`: body testů 0, body mimo testy 0, plán bez `--precise`
i s ním 0 rozdílů; liší se stav jediného mutanta, `852415 killed→timeout` (viz sledovaní mutanti).
S `--ignore=852415` „Identical.“ (exit 0).

**Denní doba v sadě acme-cms.** Modul otevírací doby bere skutečný čas v `Europe/Prague`
(`src/Plugins/Business/Modules/OpeningHoursModule.php:465`) a bez vyplněné doby kreslí ukázku 9:00–17:00
(`:469`). Druhá část podmínky v `src/Plugins/Business/OpeningHours/OpenStatusCalculator.php:55` se
vyhodnotí, jen když úsek už začal; jinak vrátí `:65`–`:66` zavřeno. Záznam spuštěný před 9:00 pražského
času proto u testů `EditRenderCarriesModuleIdTest::everyModuleTypeAnchorsItsEditorRenderWithItsId` a
`OpeningHoursModuleTest::noLocation_editor_showsSample` nedosáhne bodů 81395728 a 81395729 (mutanti na
`:55`) a plán těchto dvou mutantů se liší. Je to vlastnost projektu, ne php-strain. Výchozí stav i běhy
z 22. 12. se zaznamenávaly po 9:00, záznamy všech běhů z 23. 12. v 1:13–2:11 SEČ.

### Celá unit sada, rozpad fází (9 procesů)

Každé číslo je z jednoho běhu, žádné mediány:

| fáze | 22. 12., běh 1 | 22. 12., běh 2 | 23. 12., běh 1 | 23. 12., běh 2 |
|---|---|---|---|---|
| kompilace | 45,14 s | 47,84 s | 45,00 s | 50,22 s |
| záznam (7038 testů) | 250,23 s (248,94 s v testech) | 259,14 s (257,67 s) | 252,75 s (251,35 s) | 266,15 s (264,49 s) |
| mutace (38 106 spuštěných mutantů) | 541,31 s | 542,22 s | 533,21 s | 548,19 s |
| – do prvního výsledku | 11,58 s | 11,94 s | **11,37 s** | **13,80 s** |
| – forky a testy po něm | 529,73 s | 530,28 s | 521,84 s | 534,38 s |
| celkem | 836,68 s | 849,20 s | **830,97 s** | **864,55 s** |

Load average na začátku a konci: běh 1 2,82 → 13,08 (1 min), běh 2 3,49 → 5,44; cizí kontejnery jako dřív.
Cíl „první výsledek do 30 s“ je splněný v obou bězích. Celkový čas v rozptylu běhů z 22. 12. není: 830,97 s
je pod oběma (836,68 s a 849,20 s), 864,55 s nad oběma. Design čekal stejný nebo o něco kratší čas; dva
jednotlivé běhy na každé straně nepodporují ani úsporu, ani zdražení. Čas samotných kontrol změřený není
(`phases.php` ho nerozepisuje).

### Stavy proti výchozímu stavu (skutečné časy)

Body a plán: v obou bězích jen rozdíl denní doby (dva testy, mutanti 81395728/81395729). Stavy:

| id | mutátor, místo | výchozí 1 | 23. 12. běh 1 | 23. 12. běh 2 | limit výchozí → běh 1 / běh 2 (alarm) | zařazení |
|---|---|---|---|---|---|---|
| 852415 | LogicalAndAllSubExprNegation, `src/Ai/Builder/PageEditApplier.php:1209` | killed | **timeout** | **timeout** | 1,00 s (2 s) → 1,01 / 1,01 s (2 s) | ve všech 4 bězích s kontrolami `timeout`, v 5 dřívějších `killed`; nejspíš důsledek rozvrhu (zátěž od kontrol na začátku fáze), neměřeno; níže |
| 46202915 | ArrayItemRemoval, `src/Build/Variables/PaletteTradeClass.php:76` | killed | **timeout** | killed | 3,58 s (4 s) → 1,98 s (2 s) / 2,10 s (3 s) | hrana limitu, jako 22. 12. |
| 85917746–85917754 (9) | MethodCallRemoval a FalseValue, `src/Plugins/Eshop/Modules/CheckoutElements/CheckoutAddressModule.php:234`–`:289` | escaped | **timeout** | escaped | 1,81 s (2 s) → 1,64 / 1,66 s (2 s) | otevřený problém: skupinové zdržení (níže) |

Sledovaní mutanti: 6619163 a 6619171 `escaped` v obou bězích (limit 1,47 / 1,45 s, alarm 2 s), 76349472
`killed` (1,00 s). **852415 přibývá mezi sledované:** mutant v `subtreeOf()` (`PageEditApplier.php:1205`–`:1216`)
vkládá kořen pořád znovu, smyčka nekončí a pole roste, dokud `memory_limit` 1024M neskončí fatální chybou
(`killed`). Rozhoduje tedy závod mezi plněním paměti a alarmem 2 s.

- **Samotný se skutečným limitem, bez jakékoli kontroly, vyprší 3 ze 3** (`task1/repro/run.sh`, `--jobs=1`,
  celý worker 2,24–2,30 s). S limitem zvednutým 3 ze 3 `killed` za 3,24–3,44 s; s 8 zátěžovými smyčkami
  vedle 2,55–2,63 s `timeout` a 5,28–5,64 s `killed`.
- **Ve všech pěti bězích celé sady před kontrolami vyšel `killed`** (výchozí 1 a 2, 22. 12. ověřovací, 1 a 2),
  **ve všech čtyřech bězích s kontrolami `timeout`.**
- **Závěrečná revize v kódu nenašla jiné vysvětlení než zátěž, ta ale není náhodná.** Mutant leží na pozici
  410 z 38 106. Mutanti mají jen jeden proces, dokud kontroly neskončí, takže rané pozice běží vždy ve chvíli,
  kdy žije až `jobs − 1` těžkých kontrol. Mutant, o jehož stavu rozhoduje rychlost a který je v plánu brzy,
  se proto teď na projektu s dlouhými vynechanými testy kloní k `timeout`.
- **Je to úvaha, ne měření.** Potvrdil by ji běh jen fáze mutací, který 852415 postaví až za kontroly.
- **Proč v dřívějších bězích celé sady vyšel `killed`, když samotný vyprší, vysvětlené není.**

Seznam pro `--ignore` při srovnání se skutečnými časy je teď
`76349472,46202915,6619163,6619171,852415`. *Stav po `daca667` (23. 12. 2026, odpoledne):* beze změny, k tomu
85917746–85917754; 6619163, 6619171 a 85917746–85917754 jen prozatímně, viz oddíl „Opakování vypršených
mutantů: výsledek“.

### Skupinové zdržení sousedních mutantů (otevřený problém)

Dva výskyty, pravděpodobně stejný jev; příčina u obou neznámá: sousední mutanti v plánu skončí `timeout`
zároveň, i když každý samotný doběhne hluboko pod alarmem. První výskyt byl na kódu bez kontrol, to je jedno
pozorování, ne důkaz, že kontroly s jevem nesouvisí.

- **22. 12., běh 1 pokusu (kód bez kontrol):** 6619163 a 6619171 (`src/Ai/Markdown/FrontMatterParser.php:33`
  a `:45`), limit 1,48–1,49 s, alarm 2 s; samotný worker 0,59–0,69 s, 12 ze 12 `escaped` (oddíl „Pozorování 2“).
- **23. 12., běh 1:** devět mutantů 85917746–85917754 na pozicích plánu 34313–34321, tedy souběžně na všech
  9 procesech, asi v 90 % fáze mutací (kolem 2:00 SEČ). Pokrývají je dva testy
  `EditRenderCarriesModuleIdTest` (71,3 a 54,9 ms v záznamu); limit 1,64 s, alarm 2 s (výchozí stav 1,81 s,
  také alarm 2 s – alarm se nezměnil). Samotné (`task1/repro/run.sh`): všech 9 `escaped`, celý worker
  0,85–0,98 s se skutečným limitem a 0,71–0,80 s s limitem zvednutým, včetně startu (0,18 s). Ve všech
  sedmi ostatních bězích `escaped`. Vzorkovač procesů ukázal v 2:00:17 SEČ dítě staré 3 s, tedy živé
  po svém alarmu 2 s; load average za 1 min na konci běhu 13,08 (běhy samy dávají kolem 6–8). Kontroly
  skončily asi 6 min předtím.
- **23. 12., běh 2** (se vzorkováním paměti a tlaku): skupina se neopakovala, žádný jiný rozdíl stavu.
  Paměť VM: MemAvailable nejméně 2,2 GB (ze 9,7 GiB), swap celý běh téměř plný (SwapFree 0,02–2,8 MB,
  stejně jako před během), tlak na paměť `some avg10` nejvýš 0,54 %, na CPU nejvýš 9,99 %, na I/O 7,36 %.
  Domněnka, že souběžní mutanti s nekonečnou smyčkou do 1024M dostanou VM pod tlak paměti a všechno se na
  pár sekund zastaví, tím ani nepotvrzená, ani vyvrácená: v běhu 2 k zdržení nedošlo a v běhu 1 se tlak
  nevzorkoval.

Příčina je neznámá. Kandidát na nápravu viz „Pro další plán“ níže. *Stav po `daca667` (23. 12. 2026, odpoledne):* příčina dál
neznámá. Vypršený mutant se teď na konci běhu pustí znovu sám, ale ve třech bězích po změně ke skupinovému
zdržení nedošlo, takže z nich nevyplývá, jestli by ho opakování napravilo (oddíl „Opakování vypršených
mutantů: výsledek“).

### Náklady kontrol, které změřené nejsou

Na acme-cms se neprojevují (sedm vynechaných testů, žádné závislosti, zanedbatelná příprava tříd), jinde ano:

- **Mez z návrhu (kap. 5, „nanejvýš tolik co stejný počet mutantů“) neplatí, když je ve třídě s drahou přípravou
  víc testů než mutantů.** Třída s přípravou nad 1 s má vynechané všechny testy a každá kontrola platí přípravu
  znovu; mutant pokrytý všemi ji platí jednou. Příklad z revize: 200 testů pod `setUpBeforeClass` 5 s je 1000 s
  kontrol, kde kontrola 0 stála 5 s.
- **Deklarovaný řetěz k vynechaných testů** pustí v kontrolách k(k+1)/2 testů (každá kontrola i se všemi
  závislostmi).
- **Špička paměti:** naráz teď běží až `jobs − 1` nejpomalejších testů, kde je dřív jediná kontrola bez mutanta pouštěla po sobě.
  Potomek kontroly, kterého ukončí systém, skončí hláškou „the child ended without a verdict“ a běh kódem 2.

### Co se mění v „Pro další plán“ u výsledku z 22. 12.

- Položka o vynechaných testech se skrytou závislostí na pořadí je **opravená** (kontrola každého
  vynechaného testu zvlášť); zůstává jen `--no-warm`, kde se neověřuje nic.
- Přibývá skupinové zdržení (výše) a vlastnost sady: záznam závisí na denní době, srovnávací běhy proto
  buď zaznamenávat po 9:00 pražského času, nebo ověřovat jen fázi mutací nad uloženým záznamem.
- 852415: běh jen fáze mutací, který ho postaví až za kontroly, by potvrdil (nebo vyvrátil), že ho k `timeout`
  posouvá zátěž od kontrol na začátku fáze.
- Kandidát na nápravu, **nerozhodnutý**: mutanty, kteří skončili `timeout`, na konci běhu pustit znovu, každého
  samotného. Pokryl by obojí, skupinové zdržení sousedních mutantů i posun raných pozic k `timeout` během
  kontrol. *Stav po `daca667` (23. 12. 2026, odpoledne):* **zavedeno, přínos neprokázán** (`daca667`, oddíl
  „Opakování vypršených mutantů: výsledek“).

Co změřené není: čas kontrol zvlášť, příčina skupinového zdržení, vliv obou vzorkovačů na časy, víc než
dva měřené běhy (žádné mediány), Automations (nepřeměřené), náklady kontrol mimo acme-cms (oddíl výše),
příčina posunu 852415 k `timeout`.

## Opakování vypršených mutantů: výsledek (23. 12. 2026)

Kód `main` `12b875a` (změna `daca667` a `c3c5dab`) podle
`docs/superpowers/specs/2026-12-24-opakovani-vyprsenych-mutantu-design.md`: mutant, který vypršel, a jehož
testy se podle záznamu do limitu vejdou (`recorded < timeout` v položce plánu), se s `--jobs` ≥ 2 pustí na
samém konci fáze mutací ještě jednou, sám (nežije žádný jiný potomek), se stejným limitem, a hlásí se jen
tento výsledek. Mutant s testy delšími než limit se neopakuje, s `--jobs=1` se neopakuje nic. Postup jako
23. 12. (obraz `strain-bench-pcov-noxdebug`, 9 procesů, každý běh v novém kontejneru, běhy po sobě), záznamy
měřených běhů ve 13:13–13:35 SEČ. Vedle běžel vzorkovač procesů (`docker top` z hostitele každé 2 s, jen
počet potomků workeru a jejich stáří), jediný zdroj ceny opakování; jeho režie změřená není. Plán počítal
s během bez vzorkovačů; tento lehký vzorkovač po 2 s běžel přesto, kvůli měření ceny (jeho první verze byla
restartována ještě před měřeným úsekem). Výstupy:
`/private/tmp/claude-501/s/983026788199/scratchpad/bench-copy/task-rerun/`.

### Ověření stejné práce: jen fáze mutací nad záznamem výchozího stavu

Jako 23. 12.: kompilace kódem `12b875a`, manifest proti výchozímu stavu (77 489 záznamů mutantů ve všech
polích totožných, 1642 souborů), `strain-worker mutate` s 9 procesy přímo nad
`baseline-main/unit-1/recording.json`. Jeden běh, kód 0, fáze mutací 638,79 s (23. 12. 530,80 s).

`bench/same-run.php baseline-main/unit-1 <běh>`: body testů 0, body mimo testy 0, plán bez `--precise` i s ním 0,
stavy 0 – **„Identical.“ bez jakéhokoli `--ignore`** (exit 0). Na rozdíl od 23. 12. vyšel i 852415 `killed`
jako ve výchozím stavu – v rozporu s očekáváním návrhu (stabilní `timeout`), viz „Stavy“.

### Celá unit sada, rozpad fází (9 procesů)

Každé číslo je z jednoho běhu, žádné mediány:

| fáze | 22. 12., běh 1 | 22. 12., běh 2 | 23. 12., běh 1 | 23. 12., běh 2 | opakování, běh 1 | opakování, běh 2 |
|---|---|---|---|---|---|---|
| kompilace | 45,14 s | 47,84 s | 45,00 s | 50,22 s | 45,02 s | 55,72 s |
| záznam (7038 testů) | 250,23 s (248,94 s v testech) | 259,14 s (257,67 s) | 252,75 s (251,35 s) | 266,15 s (264,49 s) | 249,13 s (247,69 s) | 260,62 s (258,83 s) |
| mutace (38 106 spuštěných mutantů) | 541,31 s | 542,22 s | 533,21 s | 548,19 s | **672,00 s** | **704,82 s** |
| – do prvního výsledku | 11,58 s | 11,94 s | 11,37 s | 13,80 s | 11,46 s | 12,10 s |
| – forky a testy po něm | 529,73 s | 530,28 s | 521,84 s | 534,38 s | 660,54 s | 692,72 s |
| – z toho opakování na konci (vzorkovač, ±2 s) | – | – | – | – | asi 104 s | asi 99 s |
| celkem | 836,68 s | 849,20 s | 830,97 s | 864,55 s | **966,15 s** | **1021,16 s** |

Load average na začátku a konci: běh 1 2,03 → 2,73 (1 min; 5 min 4,26 → 5,47), běh 2 2,39 → 5,68
(5 min 4,43 → 8,13). Cíl „první výsledek do 30 s“ je splněný v obou bězích. Kontroly: 8 v každém běhu
(`WarmUpPlan::checks`, 7 vynechaných testů), kód 0, prošly.

**Cena opakování.** Jak změřeno: vzorkovač zapisuje každé 2 s počet potomků workeru. Na konci fáze mutací
počet klesne ze 2–9 na nejvýš 1 a dál jde jeden potomek po druhém (nový pid zhruba každé 2 s, jednotliví delší podle svého alarmu);
čas od posledního vzorku s aspoň dvěma potomky do konce fáze mutací (začátek workeru plus doba mutace z
`phases.php`) je cena opakování: **asi 104 s a 99 s** (měřeno, přesnost asi ±2 s), v ověřovacím běhu asi 103 s.
Spočteno pro srovnání: součet alarmů mutantů, kteří vypršeli i při opakování, 93 s a 94 s (ověřovací běh 100 s);
rozdíl jsou forky a mutanti, kteří při opakování doběhli.

**Zbytek nárůstu vysvětlený není.** Fáze mutací je proti 23. 12. delší o 124–139 s (běh 1) a 157–172 s (běh 2),
opakování z toho dělá asi 104 s a 99 s; nevysvětlený zbytek je tedy asi 20–35 s (běh 1) a 58–73 s (běh 2),
dohromady 20–73 s. První pokusy jako celek tedy trvaly přibližně 568 s a 606 s (spočteno: doba mutace minus
opakování; přibližně proto, že úsek opakování obsahuje i dobíhání posledních prvních pokusů) proti 533–548 s
celé fáze mutací 23. 12. V ověřovacím běhu ten zbytek není (první pokusy asi 536 s
proti 530,80 s 23. 12.). Běh 2 byl pomalejší i v kompilaci (55,72 s proti 45–50 s) a skončil s vyšším
load average; že jde o zátěž stroje, je domněnka, neměřeno. Dva jednotlivé běhy nestačí na tvrzení, že
změna zpomaluje i první pokusy; v kódu pro to důvod nevidím.

### Kolik mutantů se opakovalo

Worker opakování nevypisuje a stav prvního pokusu se nikam neukládá. Z vlastních `manifest.json`,
`recording.json` a `results.json` každého běhu (`MutationPlan::build`, položka `recorded`):

| | ověřovací | běh 1 | běh 2 |
|---|---|---|---|
| `timeout` celkem | 251 | 251 | 251 |
| – `timeout` a `recorded < timeout` = opakován a vypršel znovu (spočteno) | 43 | 43 | 43 |
| – testy delší než limit, neopakován (spočteno) | 208 | 208 | 208 |
| různí potomci v úseku opakování (vzorkovač, dolní mez) | 43 | 47 | 43 |
| opakovaní, kteří změnili stav (odhad = potomci − 43) | aspoň 0 | aspoň 3–4 | aspoň 0 |

Z 43 opakovaných a znovu vypršelých má 41 alarm 2 s (limit 1,00–1,25 s, skutečné nekonečné smyčky), po
jednom 4 s a 7–8 s. Kteří mutanti při opakování stav změnili, z výsledků vidět není: vyjdou jako běžné
`killed`/`escaped`. Jediný doklad je tedy vzorkovaná dolní mez 0 / aspoň 3–4 / 0 mutantů, jejichž stav
opakování změnilo („4“ v běhu 1 může zahrnovat jednoho osamělého potomka prvního pokusu, proto „aspoň 3–4“). Návrh čekal 44–54 opakování; spodní konec sedí, horní ne, protože v těchto bězích
nevypršelo skupinové zdržení ani 46202915 (u 23. 12. běh 1 by se opakovalo 11 mutantů navíc).

### Stavy

- Běh 1 proti běhu 2: `same-run.php` „Identical.“ (exit 0) – body, plán i všech 77 489 stavů.
- Proti výchozímu stavu (`baseline-main/unit-1`): **stavy 0 rozdílů v obou bězích**, bez `--ignore`. Liší se
  jen body dvou testů s denní dobou a tím plán šesti mutantů (níže); exit 1 jen kvůli tomu.
- **Denní doba, druhá podoba.** Záznamy běžely v 13:13–13:17 a 13:31–13:35 SEČ, tedy uvnitř ukázkových hodin
  9:00–17:00, výchozí stav po 17:00. Testy `EditRenderCarriesModuleIdTest::everyModuleTypeAnchorsItsEditorRenderWithItsId`
  a `OpeningHoursModuleTest::noLocation_editor_showsSample` proto dosáhnou bodů 81395733, 81395734
  (`OpenStatusCalculator.php:58`) a 81395736 (`:62`) místo 81395737, 81395738 (`:65`) a 81395739 (`:66`);
  plán těchto šesti mutantů se liší („other tests“), jejich stavy ne. Je to tatáž vlastnost projektu jako
  23. 12. (záznam před 9:00), jen jiná větev; pro srovnávací běhy celé sady proto zaznamenávat po 17:00
  pražského času nebo ověřovat jen fázi mutací.
- Skupiny sousedních mutantů se stavem `timeout`: mezi 43 opakovanými a znovu vypršelými jsou skupiny
  sousedních pozic plánu (10 na `src/Build/Media/RemoteImageFetcher.php:66`–`:74`, 9 na
  `src/Plugins/Make/Patterns/TreeRePairFactorizer.php:187`–`:208`, 3, 2, 2, 2), ale každý z nich vypršel
  i ve svém opakování samotný a ve všech dřívějších bězích; žádná skupina, jejíž členové sami doběhnou,
  `timeout` neskončila.

Sledovaní mutanti ve všech bězích (výchozí 1 a 2, 22. 12. ověřovací, 1, 2; 23. 12. ověřovací, jen mutace,
1, 2; opakování jen mutace, 1, 2):

| id | limit (alarm) teď | stavy | poznámka |
|---|---|---|---|
| 852415 | 1,00–1,01 s (2 s) | killed ×5, timeout ×4 (všechny běhy s kontrolami před opakováním), **killed ×3** | **pozorovaný výsledek (`killed` 3 ze 3) je v rozporu s očekáváním návrhu** (stabilní `timeout`; sám worker s `--jobs=1` vyprší 3× ze 3, 2,24–2,30 s). Jestli se opakoval, vidět není (viz níže) |
| 46202915 | 2,00 / 2,09 s (2 / 3 s) | killed, kromě 22. 12. běh 1 a 23. 12. běh 1 (`timeout`, alarm 2 s); teď killed ×3 | hrana limitu: sám 1,87–1,92 s; s alarmem 2 s v běhu 1 tentokrát `killed` |
| 76349472 | 1,00 s (2 s) | killed, kromě výchozího běhu 2 (`timeout`); teď killed ×3 | závod paměti s alarmem |
| 6619163, 6619171 | 1,46 / 1,56 s (2 s) | escaped ve všech během celé sady; teď escaped ×3 | dřívější skupinové zdržení (jen v pokusu) |
| 85917746 (a 85917747–54) | 1,67 / 1,77 s (2 s) | escaped, kromě 23. 12. běh 1 (`timeout`, skupina 9); teď escaped ×3 | skupinové zdržení; v těchto bězích nenastalo, takže opakování nebylo vyzkoušeno |

**852415 podrobněji.** Že se v těchto bězích opakoval, vidět není: stav prvního pokusu se neukládá. Vzorkovač
viděl v úseku opakování ověřovacího běhu i běhu 2 přesně 43 pidů potomků, tytéž 43, které znovu vypršely;
opakování 852415 by bylo 44. potomkem. Buď bylo tak krátké, že spadlo mezi dva vzorky (2 s), nebo se
neopakoval a `killed` skončil už první pokus. Data to neodliší. Vysvětlení ze závěrečné revize, **domněnka**:
potomek forkovaný z teplého rodiče zdědí jeho haldu, ta se počítá do `memory_limit`, a smyčka proto dojde
k limitu dřív než v samostatné reprodukci s téměř prázdným rodičem. Změřeno jen v syntetickém skriptu:
0,74–1,12 s z prázdného rodiče, 0,30–0,34 s z rodiče, který drží 600 MB. Důsledek: „sám“ je definováno pro
každé nastavení zvlášť (teplý worker proti `--no-warm`); týž mutant může teple vyjít `killed` a s `--no-warm`
`timeout`.

Doporučený `--ignore` pro srovnání celé sady se skutečnými časy:
**`76349472,46202915,852415,6619163,6619171,85917746,…,85917754`**. U 76349472, 46202915 a 852415 rozhoduje
o stavu i samotných závod s alarmem, takže je opakování neusměrní. 6619163, 6619171 a 85917746–85917754 tam
zůstávají **prozatímně**: zdrželi se jen vedle jiných potomků, ale jestli to opakování napraví, tyto běhy
neukázaly. Stavy se shodovaly s výchozím stavem ve 3 ze 3 bězích a skupinové zdržení v nich nenastalo;
protože se stav prvního pokusu neukládá, neukazují tyto běhy přínos opakování ani jeho absenci. Ve třech
bězích po změně nebyl potřeba žádný `--ignore`; to jsou tři jednotlivé běhy, ne důkaz, že hrany zmizely.
Pro ověření jen fáze mutací nad uloženým záznamem `--ignore` nepotřeba.

### Co se mění v „Pro další plán“

- Opakování vypršených mutantů je **zavedeno, přínos neprokázán** (`daca667`). Stavy se shodovaly
  s výchozím stavem ve 3 ze 3 bězích a skupinové zdržení v nich nenastalo; stav prvního pokusu se neukládá,
  takže tyto běhy neukazují přínos opakování ani jeho absenci. Jediný doklad je vzorkovaná dolní mez
  0 / aspoň 3–4 / 0 mutantů, jejichž stav opakování změnilo. Příčina zdržení neznámá dál.
- **Nerozhodnuté:** mutanty, jejichž testy jsou samy delší než limit, rozhodnout předem bez spuštění. Na
  acme-cms jich je 208 (ve všech třech bězích), každý čeká 10 s do stropu, při 9 procesech asi 230 s fáze
  mutací (spočteno v návrhu, neměřeno). Otevřené je, jak je hlásit (dnes `timeout`, tedy „zachycen“,
  ačkoli ho nic nezachytilo) – otázka pro uživatele.
- Cena opakování asi 100 s na běh je z velké části 41 skutečných nekonečných smyček s alarmem 2 s, které
  čekají podruhé. Jestli by stálo za to je od ostatních odlišit, nerozhodnuto.
- **Nerozhodnuto:** vynucovat přesný limit z rodiče místo alarmu po celých sekundách. Spočtená úspora asi
  31–41 s z ≈100 s opakování; změní ale, kteří mutanti vyprší (každý, kdo dnes doběhne mezi limitem a
  dalším celým číslem sekund, bude `timeout`), takže stavy by se od dnešních lišily.
- **Nerozhodnuto:** běh jen fáze mutací se `STRAIN_TRACE` (stopa vypršení a opakování, `bench/README.md`),
  který ukáže, co opakování mění a jestli se 852415 opakuje.
- **Nerozhodnuto:** jestli i potomek ukončený cizím SIGKILL (`error`, např. OOM killer systému) má dostat
  opakování o samotě.
- Změřené fakty ze závěrečné revize: PHP 8.4 nemá časovač pod sekundu (`pcntl_setitimer` chybí); čas CPU
  potomka souboj o paměť neodhalí (potomek zpomalený víc než dvakrát sousedy, kteří přehazují paměť, má
  pořád CPU/wall 0,95), takže pravidlo „opakovat jen při nedostatku CPU“ není spolehlivé.

Co změřené není: mediány (každý údaj je jeden běh), stav prvního pokusu jednotlivých mutantů, kteří opakovaní
mutanti změnili stav, příčina delších prvních pokusů v obou měřených bězích, režie vzorkovače, Automations
(nemá žádný vypršelý mutant, nepřeměřeno).

## Opakování vypršených mutantů: běh se záznamem `STRAIN_TRACE` (24. 12. 2026)

Jeden běh, jen fáze mutací nad záznamem výchozího stavu (`unit-1`), kód `e0892fa`, 9 procesů, se záznamem
`STRAIN_TRACE` (popis v `bench/README.md`). Fáze mutací 679,4 s, kód ukončení 0, stejní mutanti jako ve
výchozím stavu a **0 rozdílných stavů** proti němu, bez `--ignore`.

Tento běh doplňuje oddíl výše: skupinové zdržení se v něm vyskytlo a opakování ho opravilo.

| | počet |
|---|---|
| první pokusy se stavem `timeout` | 297 |
| – testy delší než limit, neopakuje se | 208 |
| – zařazeno k opakování | 89 |
| opakování, stav znovu `timeout` | 43 |
| opakování, stav jiný | 46 (45 `escaped`, 1 `killed`) |
| první pokusy s verdiktem po limitu (před budíkem) | 10 (5 `killed`, 5 `escaped`) |

- **46 mutantů by bez opakování vyšlo `timeout`, ač je žádný test nezachytí.** 44 z nich je souvislá řada
  `85917701`–`85917746` (do ní patří dříve pozorovaná devítice `85917746`–`85917754` jen svým prvním
  členem), dál `49872898`, `85983236` a `852415`. Výchozí stav je má jako `escaped` (`852415` jako `killed`).
- **Zdržení není procesorové.** První pokus těchto 45 mutantů spotřeboval 0,13–0,43 s procesorového času
  za 2–4 s do budíku (ostatních dětí naživu 7–8); samotné doběhly za 0,14–0,56 s. Proces tedy na něco
  čekal. Na co, změřené není.
- **`852415` se opakoval**: první pokus `timeout` (budík po 2,02 s, procesor 2,00 s, vrchol paměti
  724 MB), opakování `killed` za 1,53 s koncem procesu při vrcholu 1 025 MB, tedy na paměťovém limitu.
  To potvrzuje výklad, že o jeho stavu rozhoduje závod budíku s limitem paměti; proč samotný běží rychleji,
  změřené není (procesor/čas je v obou pokusech 0,99–1,00).
- **Cena:** 89 opakování trvalo dohromady 109,3 s; 100,4 s z toho je 43 mutantů, které vypršely znovu,
  8,9 s je 46 opravených.
- **Pravidlo „opakuj jen při nízkém procesorovém čase“ by tu nestačilo:** z 43 znovu vypršených má
  10 poměr procesor/čas ≤ 0,2 (čekají, ne počítají) a `852415` má 0,99 a přesto se opakováním změnil.
- **Přesný limit místo budíku** by v tomto běhu změnil stav 10 mutantů, které doběhly mezi limitem
  a budíkem.

Stav nápravy se tím mění ze „zavedeno, přínos neprokázán“ na **zavedeno, přínos pozorován v jednom běhu
z jednoho**. `6619163`, `6619171` a `85917746`–`85917754` zůstávají v doporučeném `--ignore` prozatímně,
dokud to nepotvrdí další běhy.

## Unsupported podle mutátoru (celé `src`, vstup pro plán 2)

9291 z 77 489 mutantů (12 %): 8946 tvar, 345 konstantní kontext.

| mutátor | počet | důvod |
|---|---|---|
| PublicVisibility | 6182 | tvar |
| ArrayItem | 2173 | tvar |
| SpreadOneItem | 194 | tvar |
| SpreadRemoval | 194 | tvar |
| FalseValue | 114 | konstantní kontext |
| NullSafeMethodCall | 109 | tvar |
| DecrementInteger | 100 | konstantní kontext |
| IncrementInteger | 100 | konstantní kontext |
| ProtectedVisibility | 34 | tvar |
| Catch_ | 30 | tvar |
| ElseIfNegation | 24 | tvar |
| TrueValue | 21 | konstantní kontext |
| OneZeroFloat | 8 | konstantní kontext |
| NullSafePropertyCall | 3 | tvar |
| ArrayItemRemoval | 2 | konstantní kontext |
| Finally_ | 2 | tvar |
| UnwrapArrayValues | 1 | tvar |

Největší přínos má přepínač pro viditelnost metod (PublicVisibility + ProtectedVisibility,
6216); ten ale potřebuje reflexi projektu, jinak vytvoří mutanty, které Infection vynechává
(viz Automations, 44 navíc). Druhý je ArrayItem (2173).

## Opravy, které srovnání vynutilo

Každá je samostatný commit s testem.

1. `fix: judge test issues by phpunit's exit code rules as infection runs it` – php-strain
   rozhodoval o varováních jinak než PHPUnit pod Infection; základní běh Automations padal na
   dvou varováních potlačených `@` (jedno v projektu, jedno v interceptoru php-strain).
   Pravidla failOn* a filtr potlačených problémů teď odpovídají PHPUnit 11 s
   `failOnRisky`/`failOnWarning`, které Infection doplňuje.
2. `fix: end forked children without php's shutdown` – potomci procesu končili přes celý
   shutdown PHP; fáze mutací s 1 procesem trvala 12,1 s, po opravě 5,2 s.
3. `fix: compile enums, traits and classes whose parent cannot be loaded` – kompilátor spadl na
   340 z 1642 souborů `src` (výčty, traity, třídy s nenačitatelným předkem), protože
   reflexe Infection potřebuje deklarované třídy. Po opravě 0 pádů, výsledek Automations beze změny.
4. `fix: never wrap a link of a nullsafe chain in a switch` – přepínač uprostřed řetězce `?->`
   přerušil zkrácené vyhodnocení; dva testy projektu padaly v záznamovém běhu.
5. `fix: keep the original lines in the rewritten variants` – varianty se tiskly znovu, takže
   v 1568 z 1642 souborů se posunuly řádky, zatímco soubor si nechal původní cestu. Test
   projektu, který čte zdroj metody podle řádků z reflexe, padal; měnily se i `__LINE__`
   a řádky výjimek. Teď každý příkaz, klíčové slovo funkce či třídy a zavírací závorka těla
   zůstávají na původním řádku. Známá mez: tělo-less metoda (abstraktní, v rozhraní) se
   signaturou přes víc řádků končí na prvním řádku.

## Shrnutí vůči kap. 3

Po opravách z finální revize; srovnání stavů stojí na jediném modulu (Automations), na kterém se
ladilo pět oprav popsaných výše, a veřejné projekty z kap. 8 specifikace zatím změřené nejsou.

| cíl | výsledek |
|---|---|
| zrychlení ≥ 8× (Automations, stejné procesy) | splněno: po levnějším záznamu (`e8fc879`) 20,7× (1 proces), 15,9× (9 procesů) s Infection v nejvýhodnějším nastavení (PCOV, bez Xdebugu), na spuštěný mutant 18,0× a 13,8×; starší řádek 20,4× a 16,2× (na spuštěný mutant 17,7× a 14,0×); před opravami 17,4× a 16,1× (na spuštěný mutant 15,1× a 14,0×), v ostatních nastaveních 16,3× až 18,5× |
| ≥ 99 % mutantů Infection | splněno na Automations: 100 % (párování jen podle obsahu diffu) |
| žádné mutanty navíc | splněno s výhradou: php-strain vytváří 44 `PublicVisibility` navíc; nepočítají se jen proto, že jsou `unsupported` |
| shoda stavu ≥ 99 % | splněno na Automations: 100,00 % (Infection s PCOV, 2161 z 2161); před opravami 99,91 % s Xdebugem (oba rozdíly vysvětlené) |
| `--check-warm` | 0 rozdílů |
| celá unit sada, zrychlení ≥ 5× | **neprokázáno** (měřeno před opravami): Infection nedoběhl (paměť), doložená dolní mez 1,69×; php-strain 1390 s, z toho záznam 634 s |
| celá unit sada po levnějším záznamu (design 2026-12-22) | záznam 250 / 259 s (cíl ≤ 300 s splněn), do prvního výsledku 11,6 / 11,9 s (cíl ≤ 30 s splněn), celkem 837 / 849 s proti 1545 / 1576 s (dva běhy, 9 procesů); stavy a plán totožné s výchozím stavem, jediný rozdíl 46202915 na hraně limitu |
| celá unit sada s kontrolou vynechaných testů (design 2026-12-23) | 8 kontrol (7 vynechaných testů + kontrola 0), všechny prošly, exit 0; do prvního výsledku 11,4 / 13,8 s (cíl ≤ 30 s splněn), celkem 831 / 865 s proti 837 / 849 s (dva jednotlivé běhy, 9 procesů); celkový čas jeden běh pod, jeden nad oběma běhy z 22. 12., úsporu ani zdražení nedokládá; jen fáze mutací nad záznamem výchozího stavu: body a plán totožné, jediný rozdíl stavu 852415 (`timeout` ve všech 4 bězích s kontrolami, `killed` v 5 předchozích; nejspíš důsledek rozvrhu, kdy rané pozice plánu běží vedle kontrol, neměřeno); otevřené: skupinové zdržení sousedních mutantů, potvrzení u 852415 |
| celá unit sada s opakováním vypršených mutantů (design 2026-12-24) | jen fáze mutací nad záznamem výchozího stavu totožná bez `--ignore`; dva měřené běhy: stavy totožné s výchozím stavem i mezi sebou (body a plán liší jen denní doba projektu), 43 mutantů opakovaných a znovu vypršelých, 208 neopakovaných; opakování asi 104 / 99 s (vzorkovač), celkem 966 / 1021 s proti 831 / 865 s (dva jednotlivé běhy, 9 procesů; asi 20–73 s nárůstu mimo opakování nevysvětleno – běh 1 asi 20–35 s, běh 2 asi 58–73 s; přínos opakování neprokázán: stav prvního pokusu se neukládá, doložena jen dolní mez 0 / aspoň 3–4 / 0 změněných stavů) |
| záložní běh `--fallback-all` na Automations (24. 12. 2026) | stavy totožné se sdíleným během u všech 2453 mutantů, shoda s Infection 100,00 %; **pomalejší než Infection**: medián 170,26 s (9 procesů) a 462,04 s (1 proces) proti 56,16 s a 131,18 s Infection z 22. 12. (3,03× a 3,52×, dnes při vyšší zátěži); `--fallback-record=class` zlevní záznam 2,4–10× (tři dvojice běhů: 4,4×, 2,4×, 10,4×), fázi mutací měřitelně ne; celá unit sada bez voleb: 0 testů v záložním běhu, stavy a plán totožné s výchozím stavem, 1041 s (jeden běh, první zabil OOM killer VM) |

## Záložní běh: měření (24. 12. 2026)

Kód `main` `176930f` (záložní běh: testy spouštěné vlastním `vendor/bin/phpunit` projektu v samostatných procesech,
volby `--fallback=PATTERN`, `--fallback-all`, `--fallback-record=test|class`, `--show-fallback`). Obraz
`strain-bench-pcov-noxdebug`, každý běh v novém kontejneru, běhy po sobě, nic dalšího z mé strany souběžně.
Výstupy: `/private/tmp/claude-501/s/983026788199/scratchpad/bench-copy/task7-fallback/`; čísla všech běhů na
Automations v `data/2026-12-24-fallback-automations-runs.csv`, celá sada v `data/2026-12-24-fallback-unit-phases.txt`.

**Zátěž stroje byla vyšší než při dřívějších měřeních.** Load average (1 min) na začátku a konci běhů na Automations
3,7–14,2 (dřív 2–7), VM s plným swapem (SwapFree 0–260 kB) a podle `/proc/pressure/memory` chvílemi pod tlakem
paměti (`full avg60` 21 % hned po prvním běhu celé sady). Vedle trvale běžících cizích kontejnerů se střídaly
krátkodobé cizí kontejnery, které zachycený snímek `docker stats` ukázal kolem 95–110 % jednoho jádra. Kontrola:
týž sdílený běh na Automations (`bin/strain` bez voleb) trval 7,25 s (9 procesů) a 17,57 s (1 proces) proti
mediánům 3,53 s a 6,33 s z 22. 12. Všechny časy níže jsou proto pesimistické a mezi sebou srovnatelné jen hrubě.

### Jak se měřilo

Skripty jsou od opravy 1 v `bench/` (`fallback-run.sh`, `rusage.php`, `same-states.php`, `fallback-plan.php`,
postup v `bench/README.md`, „Measuring the fallback run“); měřilo se jejich ekvivalenty s pevnými cestami, zobecněné
kopie jsou zkontrolované jen syntakticky, znovu nespuštěné.

- **Celkové časy** (`fb-*`): `php -d memory_limit=-1 bin/strain --configuration=bench-automations.json5
  --threads=N --tmp-dir=/work/strain --log-json=… --no-progress --fallback-all`, tedy příkaz `bench/run.sh`
  (`TOOLS=strain`, `STRAIN_ARGS=--fallback-all`), ale spuštěný přes malý obal, který po skončení přečte
  `getrusage(RUSAGE_CHILDREN)`.
- **Rozpad fází** (`fbsteps-*`, `fbclass-*`): tři kroky, které `bin/strain` spouští, se stejnými argumenty
  (`-d opcache.enable_cli=0`; `strain-worker record … --jobs=N --fallback-record=test|class --fallback-all`;
  `strain-worker mutate … --jobs=N --timeout=10 --no-progress --report-fd=9` se standardními proudy na
  `/dev/null`), každý pod týmž obalem. `bench/phases.php` volby záložního běhu nepředává, proto se nepoužil.
- **Procesorový čas** dvěma způsoby, které se ve všech bězích shodují do 0,2 s: `getrusage(RUSAGE_CHILDREN)` obalu
  (uživatelský + systémový čas všech potomků, na které se čekalo, tedy i dětí workeru a procesů PHPUnit záložních
  běhů) a rozdíl `usage`/`user_usec`/`system_usec` z `cpu.stat` cgroup kontejneru (všechny procesy kontejneru,
  i nesklizené). Shoda znamená, že žádný proces nezůstal nesklizený.
- **Paměť** dvakrát, s různým významem: `memory.peak` cgroup kontejneru je vrchol **součtu** paměti všech procesů
  kontejneru včetně tmpfs `/work` (zkompilované varianty, cache) a stránkové cache souborů projektu; nedá se
  vynulovat (cgroup je v kontejneru jen pro čtení), takže po každém kroku ukazuje vrchol od začátku kontejneru,
  ne vrchol kroku. `ru_maxrss` z `getrusage` je RSS **největšího jednotlivého** procesu (sdílené stránky po forku
  započtené v každém), ne součet stromu.
- Počet spuštěných procesů z čítače PID kontejneru (poslední pole `/proc/loadavg`) jen v posledních čtyřech bězích;
  je to čítač přidělených PID, ne přesný počet procesů PHPUnit.
- Infection se nepřeměřoval: čísla 56,16 s (9 procesů) a 131,18 s (1 proces) jsou z 22. 12. (oddíl Automations),
  z jiného dne a při jiné (nižší) zátěži stroje.

### Automations s `--fallback-all`

Všech 299 testů v záložním běhu („Fallback run: 299 tests (--fallback-all: 299)“, s řádkem `Hint:` doporučujícím
`--fallback-record=class`), všech 1369 spuštěných mutantů rozhodnutých v záložním běhu („Decided in the fallback
run: 1369 mutants“). Všechny běhy skončily s exit 0.

| procesů | `bin/strain --fallback-all` (běhy) | medián | Infection medián (22. 12.) | poměr php-strain / Infection | sdílený běh dnes |
|---|---|---|---|---|---|
| 9 | 170,26 / 122,31 / 188,85 s | **170,26 s** | 56,16 s | **3,03×** (rozsah 2,18–3,36×) | 7,25 s |
| 1 | 462,04 / 463,95 / 360,28 s | **462,04 s** | 131,18 s | **3,52×** (rozsah 2,75–3,54×) | 17,57 s |

**Očekávání specifikace „ne pomalejší než Infection“ splněné není:** s `--fallback-all` byl php-strain v každém
z šesti běhů pomalejší než medián Infection, při 9 procesech 2,2–3,4×, při 1 procesu 2,7–3,5×. Část rozdílu jde
na vrub vyšší zátěže dnes; kolik, změřené není (Infection ve stejném sezení neběžel). Pro představu, **odhad, ne
měření**: kdyby se záložní běh zpomalil stejně jako dnešní sdílený běh proti 22. 12. (2,05× při 9 procesech,
2,78× při 1), vyšlo by asi 83 s a 166 s, tedy stále asi 1,5× a 1,3× pomaleji než Infection.

Rozpad fází (9 procesů; běhy 1–3 po sobě, 4–5 o hodinu později při nižší zátěži, střídavě s běhy
`--fallback-record=class` níže; 1 proces jeden běh):

| běh | kompilace | záznam | mutace | celkem | CPU záznamu (u+s) | CPU mutací (u+s) | `memory.peak` po záznamu / po mutacích | load 1 min začátek → konec |
|---|---|---|---|---|---|---|---|---|
| 9 procesů, 1 | 2,80 s | 25,09 s | 143,74 s | 171,63 s | 55,7 s | 336,2 s | 239 / 310 MiB | 7,5 → 9,6 |
| 9 procesů, 2 | 3,11 s | 38,13 s | 164,22 s | 205,46 s | 68,7 s | 357,0 s | 256 / 305 MiB | 9,6 → 10,4 |
| 9 procesů, 3 | 3,83 s | 25,59 s | 162,09 s | 191,51 s | 56,0 s | 354,6 s | 284 / 336 MiB | 10,4 → 11,3 |
| 9 procesů, 4 | 1,89 s | 13,58 s | 88,15 s | 103,62 s | 38,7 s | 246,8 s | 247 / 273 MiB | 4,2 → 6,4 |
| 9 procesů, 5 | 1,86 s | 13,71 s | 126,80 s | 142,37 s | 39,2 s | 308,9 s | 247 / 297 MiB | 7,4 → 8,7 |
| 9 procesů, medián (po sloupcích) | 2,80 s | 25,09 s | 143,74 s | 171,63 s | 55,7 s | 336,2 s | | |
| 1 proces | 2,50 s | 79,20 s | 390,14 s | 471,84 s | 34,5 s | 183,3 s | 117 / 153 MiB | 8,3 → 6,2 |
| sdílený běh, 9 procesů | 3,25 s | 0,25 s | 2,97 s | 6,47 s | 0,1 s | 8,1 s | 63 / 80 MiB | 11,1 → 11,1 |
| sdílený běh, 1 proces | 1,94 s | 0,27 s | 6,12 s | 8,33 s | 0,1 s | 4,8 s | 67 / 67 MiB | 3,7 → 3,8 |

Celé běhy `bin/strain`: CPU (u+s) 374,3 / 329,4 / 411,1 s při 9 procesech a 218,3 / 217,7 / 191,3 s při 1 procesu
(sdílený běh 10,8 s a 9,8 s); `memory.peak` 349 / 310 / 320 MiB a 146 / 167 / 182 MiB (sdílený 172 a 102 MiB).
Největší jednotlivý proces ve všech bězích 68,4–68,8 MiB (kompilace); v záznamu se záložním během 47,2–48,3 MiB,
v mutacích 48,4–48,9 MiB (sdílený běh: 57,5 a 61,8 MiB). Paměť tedy není problém. Celé běhy `bin/strain` se záložním během mají `memory.peak` asi 1,8–2,0× sdíleného běhu
(9 procesů: 310–349 proti 172 MiB) a 1,4–1,8× (1 proces: 146–182 proti 102 MiB); naráz žije až 9 procesů PHPUnit.
Po krocích vychází poměr vyšší, 3,4–4,2× při 9 procesech (273–336 proti 80 MiB po mutacích), protože sdílený běh
po krocích měl nižší vrchol (80 MiB) než sdílený běh `bin/strain` (172 MiB); proč, rozebrané není.

Kam jde čas: záložní test se v záznamu zapíše časem celého svého procesu, při 9 procesech medián 0,78 s na test
(součet 259 s za 299 testů); ve sdíleném záznamu výchozího stavu je to 0,13 s za celou sadu. Ve fázi mutací spustí každý ze 1369
mutantů 2,01 třídy v průměru (6,12 testu), tedy mezi 1538 (každý zabitý jen první třídu) a 2746 procesy PHPUnit
(spočteno z plánu a stavů); čítač PID ukázal 1772 a 1781 nových PID během fáze mutací (běhy 4 a 5), zhruba jeden
na záložní běh. Na proces vychází asi 0,15–0,2 s procesorového času, při 1 procesu asi 0,22 s času na proces.
Infection spouští 1578 procesů s mutanty (oddíl Automations) – podobný počet, ale jeho procesy jsou levnější:
php-strain s `--fallback-all` přidává na každý záložní běh start PHP a PHPUnit, sestavení celé sady a přípravu
záložního běhu. Proč je proces záložního běhu dražší než proces Infection, rozebrané není.

`--fallback-record=class` (jeden proces PHPUnit na třídu místo na test v záznamu):

| běh | kompilace | záznam | mutace | celkem | CPU záznamu (u+s) | CPU mutací (u+s) | `memory.peak` po záznamu / po mutacích | load 1 min začátek → konec |
|---|---|---|---|---|---|---|---|---|
| 9 procesů, 1 | 1,89 s | 3,11 s | 80,46 s | 85,46 s | 8,4 s | 230,3 s | 232 / 249 MiB | 6,2 → 7,3 |
| 9 procesů, 2 | 1,88 s | 3,12 s | 95,23 s | 100,23 s | 8,5 s | 258,4 s | 259 / 293 MiB | 6,3 → 7,8 |
| 9 procesů, 3 | 2,65 s | 5,75 s | 115,51 s | 123,91 s | 11,8 s | 286,7 s | 230 / 279 MiB | 8,7 → 7,0 |
| 1 proces | 1,89 s | 7,62 s | 206,72 s | 216,23 s | 4,8 s | 131,1 s | 71 / 104 MiB | 6,9 → 3,8 |

- **Záznam je s `class` levnější, 2,4–10× ve třech dvojicích**: střídavě měřené dvojice při 9 procesech 13,58 →
  3,12 s (4,4×) a 13,71 → 5,75 s (2,4×), CPU 38,7 → 8,5 s (4,6×) a 39,2 → 11,8 s (3,3×); při 1 procesu 79,20 →
  7,62 s (10,4×; jeden běh každého, při různé zátěži).
  Čítač PID: 307 nových PID v záznamu s `test` (299 testů), 71 s `class` (63 tříd).
- **Fáze mutací se střídavým měřením neliší víc, než kolik dělá zátěž**: dvojice 88,15 / 95,23 s a 126,80 /
  115,51 s. První běh s `class` (80,46 s) a jediný s 1 procesem (206,72 s proti 390,14 s) běžely při nižší zátěži
  než srovnávané běhy s `test`; jejich rozdíl tedy za úsporu `class` nepovažuju. Plán s `class` vybírá na mutanta
  víc testů (11,77 proti 6,12, každý test třídy dostane vše, čeho dosáhl proces třídy), ale stejný počet tříd
  (2,01) a tedy stejné meze počtu procesů; čítač PID 1673 a 1754 (proti 1772 a 1781).
- I nejrychlejší běh s `class` (85,46 s při 9 procesech, 216,23 s při 1) je pomalejší než medián Infection
  (56,16 s, 131,18 s).

### Shoda stavů

`--fallback-all` proti sdílenému běhu na Automations: **každý mutant má stejný stav**, ve všech bězích. Porovnány
stavy z `results.json` všech 2453 mutantů (953 `killed`, 451 `escaped`, 757 `uncovered`, 292 `unsupported`, 0
`timeout`) sdíleného běhu s 9 procesy proti každému z 12 běhů s `--fallback-all` (1 i 9 procesů, celé běhy i po krocích),
4 běhům s `--fallback-record=class`, třem dalším sdíleným během a výchozímu stavu z 22. 12.
(`baseline-main/automations`): **0 rozdílů**, žádný mutant na hraně limitu, takže `patch-times.php` ani
`same-run.php` nebyly potřeba. Body a plán se mezi sdíleným a záložním během liší z podstaty (záložní test dosáhne
i toho, čeho dosáhne bootstrap jeho procesu, a plán má místo tříd sdílených testů třídy záložní), proto se
srovnávají jen stavy. `bench/compare.php` s JSON reporty Infection z 22. 12. a reporty běhů s `--fallback-all`:
100,00 % (2161 z 2161) při 1 i 9 procesech, stejné počty párů ve všech třech krocích, 44 `PublicVisibility` jen
v php-strain jako dřív.

### Celá unit sada (9 procesů)

Jako v oddíle „Opakování vypršených mutantů: výsledek“: `bench/phases.php` s 9 procesy, sdílený běh bez voleb
záložního běhu.

- **První běh (záznam v 16:27 SEČ) skončil kódem 2**: `phases.php` hlásí „Step failed with exit code 9“ u kroku
  `strain-worker mutate` po asi 16 minutách fáze mutací. Proces workeru (rodič dětí s mutanty) ukončil **OOM killer
  VM** (`dmesg`: „Out of memory: Killed process 30885 (php) … anon-rss:498220kB“, `global_oom`; o 3 a 27 s dřív
  zabil procesy dvou cizích kontejnerů). Vrchol paměti kontejneru do té doby 2,10 GiB; VM měla po běhu 3,1 GB
  dostupné paměti, swap plný. Chybu v php-strain v tom nevidím: proces ukončil systém pro nedostatek paměti celé
  VM, ne php-strain. Čísla z něj nehlásím.
- **Druhý běh (záznam v 17:53 SEČ, tedy po 17:00 jako výchozí stav) s kódem 0**:

| fáze | opakování, běh 1 (23. 12.) | opakování, běh 2 (23. 12.) | záložní běh, 24. 12. |
|---|---|---|---|
| kompilace | 45,02 s | 55,72 s | 47,24 s |
| záznam (7038 testů) | 249,13 s (247,69 s v testech) | 260,62 s (258,83 s) | 259,19 s (257,68 s) |
| mutace (38 106 spuštěných mutantů) | 672,00 s | 704,82 s | 734,80 s |
| – do prvního výsledku | 11,46 s | 12,10 s | **161,24 s** (viz níže) |
| – forky a testy po něm | 660,54 s | 692,72 s | 573,56 s |
| celkem | 966,15 s | 1021,16 s | **1041,23 s** |

Load average na začátku a konci 6,14 → 4,63 (1 min; 5 min 7,04 → 8,52). CPU kontejneru (u+s) 3476 s, `memory.peak`
2,06 GiB.

- **Do záložního běhu nešel žádný test**: v `recording.json` po fázi mutací (zapisuje se znovu, když se test
  přesune) má 0 ze 7038 testů položku `fallback`, 0 testů vyřazených, `fallback-mutants.json` je prázdný seznam.
  (`phases.php` nevolá `bin/strain`, takže řádek „Fallback run:“ ani `fallback.json` nevzniká; při nule testů by
  se řádek stejně nevypsal.)
- **Celkový čas**: 1041,23 s je o 20 s (2 %) nad horním okrajem dvou běhů z 23. 12. (966,15 a 1021,16 s);
  rozptyl těch dvou byl 55 s, všech dřívějších běhů s kontrolami 831–1021 s (různé verze kódu). Je to jeden běh
  při vyšší zátěži; zdražení ani rovnost to nedokládá. Fáze mutací 734,80 s proti 672,00 / 704,82 s.
- **„Do prvního výsledku“ teď měří něco jiného.** Podle kódu (`ForkRunner`, od `afbbf85`) worker stavy mutantů zadržuje, dokud je otevřená
  nějaká kontrola (test, který neprojde, se přesune do záložního běhu a mutanti, kteří na něm závisí, se rozhodnou
  znovu), takže první znak průběhu přijde až po skončení poslední kontroly (nejdelší kontrola dřív 125–134 s).
  Čas do prvního výsledku z `phases.php` už proto není zahřátí plus první mutant a s dřívějšími čísly se nedá
  srovnávat; rozdělení fáze mutací na dva úseky tím ztrácí smysl, celková doba mutací ano.
- **Stavy a plán**: `bench/same-run.php baseline-main/unit-1 task7-fallback/unit-2`: body testů 0, body mimo testy
  0, plán bez `--precise` i s ním 0, stavy 0 – „Identical.“ bez `--ignore` (exit 0).

### Meze měření

- Zátěž stroje vysoká a proměnlivá (viz výše); rozptyl běhů při 9 procesech 103,62–205,46 s. Infection se dnes
  neměřil, poměr k němu tak srovnává dva různé dny a zátěže.
- Medián ze tří běhů jen pro celé běhy `bin/strain` (a pro fáze při 9 procesech z pěti); při 1 procesu je rozpad
  fází jen z jednoho běhu, `--fallback-record=class` při 1 procesu také.
- Vrchol paměti po krocích je kumulativní (`memory.peak` se nedá vynulovat); vrchol jednotlivých kroků ve
  smyslu součtu procesů změřený není. Procesorový čas Infection změřený není.
- Celá sada jeden úspěšný běh; první skončil zabitím od OOM killeru VM.
- Konfigurace benchmarku nemá v `phpunit.xml` žádné cíle `<logging>`, takže známé zjištění závěrečné revize
  (záložní běhy zapisují nastavené cíle `<logging>` projektu) se těchto běhů netýká; zda se v nich projevilo
  dědění živého prostředí workeru, z výsledků vidět není (stavy jsou totožné se sdíleným během).
