# Benchmark: php-strain vs. Infection na klivo-cms (prosinec 2026)

První běh php-strain na skutečném projektu. Měřeno na izolované kopii klivo-cms (bez `.env`),
nástroje skripty v `bench/` (`run.sh`, `compare.php`, `phases.php`).

## Podmínky

- Stroj: Apple M4, 10 jader. Docker Desktop 29.7.2, VM s 10 CPU a 9,7 GiB paměti.
- Na stejném Dockeru po celou dobu běžely cizí kontejnery (jeden z nich trvale kolem 86 % jednoho
  jádra), load average 4–6. Časy jsou proto zatížené šumem a spíš pesimistické pro oba nástroje.
- Obraz `strain-bench` (`bench/Dockerfile`) nad obrazem projektu: PHP 8.4 ZTS, PHPUnit 11.5.53,
  Xdebug vypnutý (`XDEBUG_MODE=off`), Infection ho zapíná jen pro sebe (`XDEBUG_MODE=coverage`).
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

Zdroj `src/Automations`, testy `tests/Unit/Automations`, profil `@default`.

| procesů | Infection (běhy) | Infection medián | php-strain (běhy) | php-strain medián | zrychlení |
|---|---|---|---|---|---|
| 1 | 133,07 / 132,25 / 131,76 s | 132,25 s | 7,13 / 6,75 / 8,30 s | 7,13 s | **18,5×** |
| 9 | 58,52 / 58,25 / 57,33 s | 58,25 s | 3,55 / 3,44 / 3,45 s | 3,45 s | **16,9×** |

Cíl ≥ 8× je splněný při obou počtech procesů.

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

Klíč mutantu je soubor, řádek, mutátor a normalizovaný diff (viz `bench/README.md`).

| | počet |
|---|---|
| mutanty jen v Infection | 0 |
| mutanty jen v php-strain | 44 (všechny `unsupported`, nepočítají se) |
| společné mutanty | 2167 |
| mutanty Infection, které php-strain přeskočil jako `unsupported` | 242 |
| vygenerováno z mutantů Infection, které nejsou `unsupported` | **100,00 %** |
| shoda stavu na společných mutantech | **99,91 %** (2165 z 2167) |

Skóre: Infection MSI 45,83 %, pokrytí 65 %, covered MSI 70,05 % (2409 mutantů včetně těch,
které php-strain neumí). php-strain MSI 44,07 %, pokrytí 65,07 %, covered MSI 67,73 %
(2167 počítaných mutantů). Rozdíl ve skóre jde celý na vrub 242 `unsupported` mutantů,
které Infection počítá a php-strain ne.

Vysvětlení všech rozdílů:

1. `src/Automations/Executor/GraphExecutor.php:1068 Identical uncovered→escaped` a
   `:1069 NotIdentical uncovered→escaped`. Podmínka `if` přes několik řádků, kterou testy
   vyhodnotí jen do prvního operandu (zkrácené vyhodnocení). Infection bere pokrytí po řádcích,
   takže mutanty na nevyhodnocených řádcích jsou pro něj nepokryté. php-strain v srovnávacím
   režimu sonduje po příkazech: příkaz `if` proběhl, mutant nebyl zasažen, počítá se jako
   `escaped`. V přesném režimu (`--precise`) vyjde `uncovered` jako u Infection. Je to vědomý
   rozdíl modelu pokrytí (příkaz vs. řádek), ne chyba.
2. 44× `PublicVisibility` jen v php-strain. Infection nemutuje viditelnost metod, které
   implementují metodu rozhraní nebo předka; zjišťuje to reflexí tříd projektu. Kompilátor
   php-strain třídy projektu nenačítá (běží bez autoloadu projektu), takže tyto mutanty vytvoří.
   Protože `PublicVisibility` zatím neumí přepínačem zapsat, končí jako `unsupported` a do
   výsledku se nepočítají. Cíl „žádné navíc“ je tedy splněný jen díky tomu; až plán 2 přidá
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
| čas (9 procesů) | **nedoběhl**: zabit po 2356,94 s (exit 9), viz níže | 1390,44 s (1390,44 / 1386,27 / 1390,87) |
| mutantů | neznámo (do pádu vyhodnotil asi 13 285) | 77 489 vytvořeno, 68 195 počítáno, 9291 `unsupported`, 3 mimo dosah |
| skóre | – | MSI 38,99 %, pokrytí 56,94 %, covered MSI 68,47 % |

**Nález: cíl zrychlení na celé sadě nejde potvrdit a podle dostupných čísel je dolní mez jen
1,7×.** Infection na celé sadě v tomto prostředí nedoběhl. První pokus spadl na limitu paměti
512 MiB v hlavním procesu po zhruba 17 350 mutantech (2604 s). Druhý s `memory_limit=-1`
skončil po 2356,94 s s exit 9 (proces zabitý signálem, nejspíš OOM killerem VM s 9,7 GiB,
na které běží i cizí kontejnery) po zhruba 13 285 mutantech. JSON report tak není a srovnání
mutant po mutantu na celé sadě nebylo možné; srovnání stojí jen na Automations. Samotný úvodní
běh Infection s pokrytím trval kolem 38 minut (z výpisu procesů), tedy déle než celý běh
php-strain. Skutečné zrychlení je proto vyšší než 1,7×, ale změřené není a cíl ≥ 5× z kroku 5 zadání
neprokazuji.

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

- Záznamový běh (jeden proces) trvá kolem 645 s proti 117 s čisté sady, tedy 5,5×. Téměř celé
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
| zrychlení ≥ 8× (Automations, stejné procesy) | splněno: 18,5× (1 proces), 16,9× (9 procesů) |
| ≥ 99 % mutantů Infection, žádné navíc | splněno: 100 %; 44 navíc jen jako `unsupported` (viz výše) |
| shoda stavu ≥ 99 % | splněno: 99,91 %, oba rozdíly vysvětlené |
| `--check-warm` | 0 rozdílů |
| celá unit sada, zrychlení ≥ 5× | **neprokázáno**: Infection nedoběhl (paměť), dolní mez 1,7×; php-strain 1390 s, z toho záznam ~645 s |
