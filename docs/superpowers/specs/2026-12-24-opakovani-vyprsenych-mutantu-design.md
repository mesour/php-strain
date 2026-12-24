# Opakování vypršených mutantů – návrh

Datum: 2026-12-24. Navazuje na `2026-12-23-kontrola-vynechanych-testu-design.md` a na otevřené body
v `docs/benchmarks/2026-12-private-project.md` („Pro další plán“).

## 1. Záměr a proč

Stav `timeout` dnes závisí na tom, co zrovna běží vedle mutanta. Na acme-cms jsou tři pozorování:

- **Mutant `852415`** (`PageEditApplier.php:1209`): nekonečná smyčka, kterou za asi 3 s ukončí paměť, proti
  budíku 2 s. Bez kontrol vynechaných testů vyšel `killed` 5× z 5, s nimi `timeout` 5× z 5.
- **Skupiny sousedních mutantů vypršených naráz**: dvojice `6619163`, `6619171` (22. 12.) a devět mutantů
  `85917746…85917754` (23. 12.). Každý z nich sám doběhne do sekundy. Příčina neznámá.
- **Mutanti na hraně limitu**, např. `46202915` (asi 1,9 s proti budíku 2 nebo 3 s).

Cílem je, aby o stavu `timeout` rozhodoval běh mutanta o samotě, ne souběh s jinými procesy.

## 2. Cíle, ne-cíle, čemu se vyhnout

**Cíle**

- Mutant, který vypršel jen kvůli zátěži stroje, dostane stav, jaký má sám.
- Stav mutanta, který vyprší i sám, zůstává `timeout`.
- Výsledky se hlásí jednou a konečné; formát `results.json` a reportu se nemění.
- Oprava hlášky: selhání společné kontroly kvůli přeskočenému testu neradí `--no-warm`.

**Ne-cíle**

- Mutanti, jejichž testy jsou samy delší než limit (na acme-cms 208 z asi 250 vypršených, pokrytých jen
  testy delšími než 20 s při stropu 10 s). Vyprší vždy, opakovat je nemá smysl. Že se hlásí jako `timeout`,
  ačkoli je nic nezachytilo, je samostatná otázka (viz kap. 7).
- Skuteční mutanti na hraně limitu (běh o samotě trvá skoro přesně limit). Opakování jim ubere vliv
  zátěže, ne vlastní rozptyl.
- Hledání příčiny skupinových zaseknutí.
- Změna limitů, stropu 10 s nebo rozvrhu kontrol.

**Čemu se vyhnout**

- Opakování, které stojí víc, než kolik druhý plán ušetřil na startu.
- Stav, který se po opakování hlásí dvakrát nebo se v průběhu mění v reportu.

## 3. Přístupy

**A. Opakovat po jednom, až všechno ostatní doběhne (zvoleno).** Po posledním mutantovi a poslední kontrole
se vypršení mutanti, u kterých to má smysl, pustí znovu, vždy jen jeden proces, se stejným limitem. Platí
výsledek opakování. Jednoznačná definice („stav o samotě“), nejvyšší cena.

**B. Opakovat po dvou až třech naráz.** Zhruba třetinová až poloviční cena, ale stav zase závisí na sousedech,
jen méně. U mutantů, kteří se perou o paměť, to nemusí stačit.

**C. Opakovat hned, když se uvolní slot.** Nejlevnější, ale opakování běží ve stejné zátěži jako první
pokus, takže neřeší nic.

**D. Neopakovat, jen sledovat.** Současný stav se seznamem výjimek.

Volím A. Cena je omezená (kap. 5) a jako jediná dává stav, který nezávisí na zbytku běhu.

## 4. Návrh

### 4.1 Koho opakovat

Mutanta se stavem `timeout`, u kterého zaznamenaný čas jeho testů a přípravy jejich tříd je menší než jeho
limit. Ostatní vypršení mutanti (testy delší než limit) se neopakují a zůstávají `timeout`.

Při `--jobs=1` se neopakuje nic: mutanti už běželi po jednom.

### 4.2 Jak

- Opakování začne, až nežije žádný mutant ani kontrola. Běží vždy jeden proces.
- Stejný limit, stejný budík, stejná cesta jako první pokus (větvení ze stejného zahřátého rodiče).
- Výsledek opakování je konečný stav, ať je jakýkoli (`killed`, `escaped`, `timeout`). Druhé opakování není.
- Chyba nástroje v opakování ukončí běh jako dnes (kód 2).
- Mutant, který se bude opakovat, se poprvé nehlásí; ohlásí se až po opakování. Ukazatel průběhu ho tedy
  vypíše na konci.
- Platí i s `--no-warm`.

### 4.3 Hláška společné kontroly

Když společná kontrola (id 0) selže jen kvůli přeskočeným testům, hláška neradí `--no-warm` (bez zahřátí by
se přeskočení vrátilo k tichému `escaped`). Říká, že testy, které v záznamu proběhly, se při opakovaném
spuštění přeskočily, a že by to rozhodlo o mutantech, které pokrývají. Znění je připnuté testem.

## 5. Co to stojí na acme-cms

Spočítáno ze dvou měřených běhů z 23. 12. (`results.json` a `recording.json`), neměřeno během:

- Vypršelo 262 a 252 mutantů. Z nich 208 má testy delší než limit a neopakuje se.
- Opakovalo by se 54 a 44 mutantů. Většina (41) má limit 1 s; jsou to nejspíš skutečné nekonečné smyčky,
  které vyprší znovu.
- Nejhorší případ, kdy všichni vyprší znovu: součet budíků 115 a 96 s, tedy asi 12 % dnešního celkového
  času (831–865 s). Kdo doběhne, stojí méně.

## 6. Ověření

- Fixture: mutant, který doběhne sám, ale vyprší, když vedle něj běží zátěž (řízeno souborem-zámkem, ne
  časem) → po změně `killed`/`escaped`, před ní `timeout`.
- Mutant s nekonečnou smyčkou → `timeout`, běží právě dvakrát.
- Mutant, jehož testy jsou podle záznamu delší než limit → `timeout`, běží právě jednou.
- Během opakování nežije žádný jiný potomek.
- `--jobs=1` → žádné opakování.
- Každý mutant je ohlášen právě jednou; počet znaků průběhu sedí.
- Přeskočený zahřátý test ve společné kontrole → kód 2, hláška bez `--no-warm`.
- acme-cms: dva měřené běhy. Očekávání: `852415` vyjde v obou stejně (sám vyprší 3× ze 3, čekám
  `timeout`); žádná skupina sousedních mutantů se stavem `timeout`, jejíž členové sami doběhnou; vypsat
  počet opakovaných a kolik z nich změnilo stav; změřit, kolik opakování přidalo.

## 7. Co návrh neřeší a co by šlo příště

Mutanty, jejichž testy jsou samy delší než limit, by šlo rozhodnout předem bez spuštění. Na acme-cms jich
je 208 a každý dnes čeká 10 s do stropu; při 9 procesech je to asi 230 s z mutační fáze. Vyžaduje to ale
rozhodnout, jak takové mutanty hlásit (dnes `timeout`, tedy „zachycen“, ačkoli ho nic nezachytilo), a to
je otázka pro uživatele, ne pro tento návrh.

## 8. Ponecháno na staviteli

- Kde se v `ForkRunner` drží fronta opakování a jak se pozná „první pokus“ od opakování.
- Odkud runner vezme zaznamenaný čas mutanta (rozšíření položky plánu, nebo výpočet předem).
- Přesné znění hlášek (anglicky).
