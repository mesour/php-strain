# Benchmark: php-strain vs. Infection na klivo-cms (prosinec 2026)

První běh php-strain na skutečném projektu. Měřeno na izolované kopii klivo-cms (bez `.env`),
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
Oba nástroje měřené střídavě hned po sobě. U 1 procesu doběhly všechny tři dvojice běhů, ale
závěrečný krok `run.sh` (medián a srovnání) selhal („line 95: status): command not found“), protože
jsem skript upravil za běhu; medián je proto spočítaný ze uložených souborů `.times` a `compare.php`
spuštěný ručně na uložených reportech; běh s 9 procesy proběhl celý normálně:

| procesů | Infection (běhy) | Infection medián | php-strain (běhy) | php-strain medián | zrychlení |
|---|---|---|---|---|---|
| 1 | 127,43 / 128,21 / 129,05 s | 128,21 s | 7,42 / 7,36 / 6,37 s | 7,36 s | **17,4×** |
| 9 | 56,31 / 56,62 / 56,73 s | 56,62 s | 3,50 / 3,50 / 3,56 s | 3,50 s | **16,1×** |

Vedlejší řádky (dřívější měření, oba nástroje také střídavě):

| nastavení Infection | procesů | Infection medián | php-strain medián | zrychlení |
|---|---|---|---|---|
| `strain-bench-pcov`, `XDEBUG_MODE=off`: pokrytí přes PCOV, Xdebug načtený (mode off) ve všech procesech | 1 | 128,22 s (126,83 / 128,22 / 128,85) | 7,50 s (6,17 / 7,93 / 7,50) | 17,0× |
| totéž | 9 | 57,15 s (56,26 / 57,15 / 57,15) | 3,50 s (3,54 / 3,50 / 3,42) | 16,3× |
| `strain-bench`, `XDEBUG_MODE=coverage`: pokrytí přes Xdebug, procesy s mutanty bez Xdebugu | 1 | 132,25 s (133,07 / 132,25 / 131,76) | 7,13 s (7,13 / 6,75 / 8,30) | 18,5× |
| totéž | 9 | 58,25 s (58,52 / 58,25 / 57,33) | 3,45 s (3,55 / 3,44 / 3,45) | 16,8× |

Cíl ≥ 8× je splněný při obou počtech procesů i v nastavení nejvýhodnějším pro Infection.
Mezi nastaveními se medián Infection liší jen o pár sekund: při 1 procesu o 4,04 s mezi
Xdebugem a PCOV bez Xdebugu, při 9 procesech o 1,63 s. Úvodní běh trvá 1–2 s a zbytek času
jdou procesy s mutanty; načtený, ale vypnutý Xdebug v nich v rámci šumu měřitelně nebrzdí
(PCOV s Xdebugem 128,22 s a 57,15 s proti 128,21 s a 56,62 s bez něj).

Rozpad php-strain (`bench/phases.php`, samostatný běh):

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

Výsledek (stejný při 1 i 9 procesech a při obou ovladačích pokrytí, kromě shody stavu):

| | počet |
|---|---|
| mutanty jen v Infection | 0 |
| mutanty jen v php-strain | 44 (všechny `unsupported`, nepočítají se) |
| společné mutanty | 2167 |
| mutanty Infection, které php-strain přeskočil jako `unsupported` | 242 |
| vygenerováno z mutantů Infection, které nejsou `unsupported` | **100,00 %** |
| shoda stavu na společných mutantech, Infection s PCOV (s Xdebugem i bez) | **100,00 %** (2167 z 2167) |
| shoda stavu na společných mutantech, Infection s Xdebugem | **99,91 %** (2165 z 2167) |

Kontrola párování: v kroku 1 nemá žádné místo (soubor, řádek, mutátor) stejný diff víckrát
na kterékoli straně a kroky 2 a 3 párují jen jediného kandidáta, takže každý z 2409 párů je
jednoznačný. Všech 688 párů z kroků 2 a 3 má na obou stranách stejný stav; oba rozdíly při
Xdebugu níže jsou páry z kroku 1 (shodný diff).

Skóre (z `stats` JSON reportu, 9 procesů): Infection s pokrytím přes Xdebug MSI 45,83 %, pokrytí
65,42 %, covered MSI 70,05 %; Infection s PCOV bez Xdebugu MSI 45,83 %, pokrytí 65,50 %, covered MSI
69,96 % (liší se jen dvěma mutanty z rozdílu 1 níže; obojí 2409 mutantů včetně těch,
které php-strain neumí). php-strain MSI 44,07 %, pokrytí 65,07 %, covered MSI 67,73 %
(2167 počítaných mutantů). Rozdíl ve skóre jde celý na vrub 242 `unsupported` mutantů,
které Infection počítá a php-strain ne.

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

`unsupported` v Automations: 286 (264 tvar, 22 konstantní kontext). Z mutantů, které vytvořil
i Infection (242): PublicVisibility 134, ArrayItem 52, SpreadOneItem 15, SpreadRemoval 15,
DecrementInteger 10, IncrementInteger 10, ElseIfNegation 2, NullSafeMethodCall 2, TrueValue 1,
FalseValue 1. Infection je vyhodnotil mimo jiné takto: PublicVisibility 93 zabito, 2 přežily,
39 nepokryto; ArrayItem 14 zabito, 14 přežilo, 24 nepokryto.

### `--check-warm`

`bin/strain --check-warm` na Automations: „Warm and cold runs agree on every mutant.“, exit 0.
**0 rozdílů.**

## Celá unit sada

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
  na Automations je to 0,18 s. Příčinu jsem nerozebíral; nejspíš zahřátí spouští testy
  stejných těžkých tříd. Vstup pro plán 2.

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

| cíl | výsledek |
|---|---|
| zrychlení ≥ 8× (Automations, stejné procesy) | splněno: 17,4× (1 proces), 16,1× (9 procesů) s Infection v nejvýhodnějším nastavení (PCOV, bez Xdebugu); v ostatních nastaveních 16,3× až 18,5× |
| ≥ 99 % mutantů Infection | splněno: 100 % (párování jen podle obsahu diffu) |
| žádné mutanty navíc | splněno s výhradou: php-strain vytváří 44 `PublicVisibility` navíc; nepočítají se jen proto, že jsou `unsupported` |
| shoda stavu ≥ 99 % | splněno: 100,00 % (Infection s PCOV), 99,91 % (Infection s Xdebugem, oba rozdíly vysvětlené) |
| `--check-warm` | 0 rozdílů |
| celá unit sada, zrychlení ≥ 5× | **neprokázáno**: Infection nedoběhl (paměť), doložená dolní mez 1,69×; php-strain 1390 s, z toho záznam 634 s |
