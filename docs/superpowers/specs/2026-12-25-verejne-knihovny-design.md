# Ověření na veřejných knihovnách a veřejný benchmark

Stav: návrh, 25. 12. 2026. Poslední položka rozsahu 0.1.0.

## Proč

Všechna dosavadní měření jsou z jednoho soukromého projektu, takže je nikdo nemůže zopakovat a o jiných
sadách neříkají nic. Před vydáním potřebujeme dvě věci:

1. **Ověření:** vědět, že php-strain na cizích sadách doběhne a dává stejné stavy jako Infection.
2. **Benchmark:** čísla, která si kdokoli pustí znovu: čas, čas procesoru a paměť obou nástrojů.

## Cíle a co cílem není

- Cíl: každá knihovna ze seznamu buď doběhne se shodou stavů s Infection, nebo má zapsaný konkrétní důvod,
  proč ne (chyba php-strain → oprava s testem; omezení → README).
- Cíl: benchmark jde pustit jedním příkazem nad připnutými verzemi.
- Není cílem vyhrát na každé knihovně. Výsledek, kde je php-strain pomalejší, se zveřejní stejně.
- Není cílem měnit knihovny. Když sada potřebuje úpravu, aby vůbec běžela, knihovna se vyřadí a důvod se zapíše.

## Zvažované přístupy

1. **Dvě fáze: nejdřív ověření, potom měření (zvoleno).** Ověření běží jednou na knihovnu, čas se nesleduje;
   najde chyby a vyřadí nevhodné knihovny. Měří se až opravený nástroj na knihovnách, které prošly.
   Cena: knihovny běží dvakrát.
2. Rovnou měřit a chyby řešit po cestě. Levnější, ale každá oprava znehodnotí už naměřená čísla.
3. Syntetický benchmark (generovaný projekt). Opakovatelný a laditelný, ale nikoho nepřesvědčí a neověří nic.

## Knihovny

Kandidáti: `brick/math`, `moneyphp/money`, `paragonie/constant_time_encoding`, `markuspoerschke/iCal`,
`coduo/php-matcher`, `league/commonmark`, `cuyz/valinor`, `giggsey/libphonenumber-for-php`.

Podmínky zařazení: PHPUnit 10.5–13, běh na PHP 8.4, sada bez mutantů zelená v kontejneru bez sítě. Každá
knihovna se připne na konkrétní značku a commit. Kdo podmínky nesplní, vypadne s důvodem v dokumentu.

## Prostředí

- Jeden obraz `strain-bench-public`: `php:8.4-cli`, `pcntl`, PCOV (pokrytí pro Infection), rozšíření, která
  knihovny potřebují (`bcmath`, `gmp`, `intl`, `mbstring`), bez Xdebug.
- Infection 0.35.16 jako `infection.phar`, s `--with-uncovered`, stejně jako v dosavadním měření.
- Konfigurace: vlastní `infection.json5` knihovny, pokud ho má (jen `tmpDir` přesměrovaný); jinak minimální
  se `source.directories: ["src"]` a výchozími mutátory.
- Kopie knihovny připojená jen pro čtení, pracovní adresáře v tmpfs, každý běh v novém kontejneru, bez sítě.

## Fáze 1: ověření

Na knihovnu jeden běh php-strain (9 procesů) a jeden běh Infection, potom `bench/compare.php`.
Zapisuje se: návratový kód, počty mutantů podle stavu, kolik testů šlo do záložního běhu a proč, shoda stavů
na společných mutantech a každý rozdíl. Rozdíl se třídí na: chyba php-strain, chyba nebo nestabilita Infection,
nestabilní test, rozdíl v pokrytí (mutant jen u jednoho nástroje).

## Fáze 2: měření

Na každou knihovnu, která prošla: 3 běhy každého nástroje střídavě, s 1 a s 9 procesy. Měří se čas běhu,
čas procesoru celého kontejneru (`cpu.stat`) a špička paměti kontejneru (`memory.peak`), pro oba nástroje
stejně. Uvádí se medián a všechny tři hodnoty.

## Výstupy

- `bench/public/`: seznam knihoven s připnutými commity, skript, který je stáhne, nainstaluje a změří.
- `docs/benchmarks/2026-12-public-libraries.md` (anglicky, je to veřejný dokument): podmínky, tabulky, rozdíly,
  vyřazené knihovny a proč.
- README, oddíl Performance: čísla z veřejných knihoven vedle dosavadních.
- Opravy chyb nalezených ve fázi 1, každá s testem.

## Co je ponecháno na provedení

Přesné značky knihoven, případné další rozšíření PHP v obrazu a to, zda se velmi dlouhé sady (nad zhruba
30 minut na běh Infection) měří celé, nebo jen s 9 procesy.
