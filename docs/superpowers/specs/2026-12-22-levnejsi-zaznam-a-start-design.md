# Levnější záznamový běh a rychlejší start mutací – návrh

Datum: 2026-12-22. Navazuje na `2026-12-21-rychle-mutacni-testovani-design.md` (dále „hlavní návrh“),
který zůstává závazný ve všem, co tento dokument nemění.

## 1. Záměr a důvod

Na malém modulu je php-strain 16–20× rychlejší než Infection. Na celé unit sadě klivo-cms
(77 489 mutantů, 7038 testů) ale velkou část času spotřebují pevné náklady před prvním mutantem:

| krok (9 procesů) | dnes |
|---|---|
| kompilace | asi 50 s |
| záznamový běh | 625 s |
| start fáze mutací → první výsledek | 380–395 s |
| zbytek fáze mutací | asi 520 s |

Cílem je tyto pevné náklady srazit, aniž se změní jediný výsledek.

Čísla pocházejí z pokusu na větvi `spike/record-cost` (místní, nepushovaná, kód na vyhození).
Celá zpráva: `/private/tmp/claude-501/s/983026788199/scratchpad/spike-record-cost.md`; ten soubor
může zmizet, podstatná čísla jsou proto zopakovaná zde.

## 2. Co pokus zjistil

- Čistá sada běží 113–118 s. Samotný záznamový worker nic nestojí (0,97× čistý běh). Stojí volání
  `M::hit(...)` a `M::probe(...)` na každém místě mutace a v každém příkazu.
- Skoro všechen čas dělají dvě třídy s těsnými smyčkami (`SkeletonInvariantsTest`,
  `OnePageInvariantsTest`). Na nich, dva běhy na variantu, čistý běh 106 s:
  - dnešní volání metody: 619 s (5,9×),
  - přímý zápis do statického pole: 308–324 s (2,9–3,1×),
  - zápis přes místní referenci na pole, jednou na funkci: 254 s (2,4×),
  - totéž a jen sondy, které některý mutant potřebuje: 247 s (2,3×).
- Záznam celé sady s nejlepší variantou: 270 s místo 625 s (jeden běh). Plán mutantů vyšel
  totožný (stejné stavy rozhodnuté předem, stejné testy pro každého mutanta).
- Sondy po blocích místo po příkazech se nevyplatí: přesná verze ušetří asi 5 % sond.
- Před prvním mutantem běží ty dvě třídy dvakrát nad mutovanou variantou kódu: v zahřátí
  (asi 190 s, z toho ostatních 788 tříd dohromady asi 10 s) a v kontrolním průchodu bez mutanta
  (asi 190 s). Všechno ostatní (start, plán, sestavení sady, fork) je pod 3 s.

## 3. Cíle, ne-cíle, anti-cíle

Cíle, měřeno na celé unit sadě klivo-cms s 9 procesy, stejný obraz a postup jako v
`docs/benchmarks/2026-12-klivo-cms.md`:

- záznamový běh nejvýš 300 s,
- od startu fáze mutací do prvního výsledku nejvýš 30 s,
- celkový čas běhu změřený a uvedený vedle dnešních hodnot.

Ne-cíle (zůstávají na později): záznam ve více procesech, pamatování záznamu mezi běhy,
zrychlení mutované varianty kódu, doměření Infection na celé sadě.

Anti-cíle – i kdyby čísla vyšla, je to neúspěch, když:

- se změní stav kteréhokoli mutanta nebo plán (mimo dva níže popsané rozdíly, které je nutné
  nejdřív vysvětlit),
- přibude způsob, jak běh tiše ohlásí špatné skóre (zejména oslabení kontroly po zahřátí),
- instrumentace změní chování testovaného kódu.

## 4. Přístupy

Zvažované cesty:

1. **Levnější značky v záznamové variantě** – vybráno. Největší přínos, změna jen v kompilátoru
   a v `M`.
2. **Zahřátí bez pomalých testů a kontrolní průchod souběžně s mutanty** – vybráno. Odstraní
   skoro celý čas před prvním mutantem.
3. Záznam ve více procesech – odloženo. Po bodu 1 by ušetřil asi 100 s a dolní mez dává nejdelší
   třída.
4. Pamatování záznamu mezi běhy – odloženo jako samostatný návrh. Největší přínos pro každodenní
   použití, ale chyba ve zneplatňování dává tiše špatné skóre.
5. Pokrytí z PCOV místo vlastních značek – zamítnuto. Vyžaduje rozšíření a přesný režim
   (`--precise`) potřebuje zásahy míst mutace, které PCOV nedá.

Uživatel schválil body 1 a 2.

## 5. Návrh

### 5.1 Značky v záznamové variantě

- Zásahy míst mutace i sondy se zapisují do jednoho veřejného statického pole v `M`: zásah pod
  kladným klíčem (id mutanta), sonda pod záporným klíčem (−číslo sondy). Číslování mutantů ani
  sond se nemění.
- **Místní forma:** funkce, metoda a uzávěr (`function`) dostanou na začátku těla jeden příkaz,
  který do místní proměnné naváže referenci na toto pole; značky v těle pak zapisují přes ni.
- **Statická forma** (zápis přímo do statického pole) se použije tam, kde místní forma nejde
  nebo by mohla být vidět:
  - šipkové funkce (`fn`) a kód mimo funkce,
  - tělo, které obsahuje `get_defined_vars`, `compact`, `extract`, `eval`, `include`/`require`
    (i `_once`), proměnnou proměnné (`$$x`, `${…}`) nebo proměnnou se jménem, které návrh pro
    místní referenci používá,
  - tělo s nejvýš jednou značkou (místní forma je tam podle mikroměření pomalejší). Počítá se
    statický počet zásahů a sond dohromady ve vlastním těle, bez vnořených uzávěrů. Práh se
    nekalibruje.
  Vnořený uzávěr se posuzuje samostatně; jeho obsah nerozhoduje o formě vnější funkce.
- Zásah musí zůstat výrazem s hodnotou `false`, aby šel vložit tam, kde je dnes `M::hit(...)`.
  Více id na jednom místě se zapisuje řetězeným přiřazením.
- Vyprázdnění pole mezi testy musí zachovat platnost už navázaných místních referencí (běžící
  generátory, rekurze, funkce na zásobníku).
- **Jen potřebné sondy:** vypisují se pouze sondy, na které se odkazuje některý mutant
  (`MutantRecord::$probe`). V pokusu to stálo jeden průchod kompilátoru navíc; jeho cena se musí
  změřit, a pokud na celé sadě přidá víc než 5 s, je potřeba to udělat bez druhého průchodu.
- Body zasažené mimo testy (`outsidePoints`) se vracejí seřazené, aby výstup nezávisel na pořadí
  zápisů.
- `M::hit()` a `M::probe()` se odstraní; testy, které je volají, se přepíšou na novou formu.
  Verze mezipaměti kompilátoru se zvýší.

Mutovaná varianta kódu se nemění.

### 5.2 Zahřátí bez pomalých testů

- Zahřátí spouští jen testy, jejichž čas ze záznamu je nejvýš 1 s. Test závislý (`@depends`) na
  přeskočeném testu se přeskočí také. Třída, jejíž vlastní režie ze záznamu (`overheadMs`)
  přesahuje 1 s, se přeskočí celá.
- Práh je konstanta; worker ho umí přijmout volbou kvůli testům. V `bin/strain` se nová volba
  nepřidává.
- Kontrola „test, který prošel v záznamu, selhal v zahřátí“ platí dál pro testy, které zahřátí
  spustí. Přeskočené testy ověří kontrolní průchod (5.3).
- `--no-warm` se nemění.
- Práh se čte z časů nového (rychlejšího) záznamu, takže množina přeskočených testů nemusí
  odpovídat žádnému dřívějšímu stavu a nekalibruje se. Správnost se neověřuje shodou množiny,
  ale shodou stavů mutantů (oddíl 6).

**Zjištění závěrečné kontroly (22. 12. 2026).** Věta „Přeskočené testy ověří kontrolní průchod“
neplatí pro skrytou závislost na pořadí (test spoléhá na stav po jiném testu bez `#[Depends]`/
`@depends`). Reprodukce: dva testy po 1,1 s v jedné třídě, druhý čte statickou proměnnou, kterou
nastaví první; zahřátí oba vynechá, dítě mutanta spustí jen druhý a ten selže bez přičinění
mutanta, takže mutant pokrytý jen jím vyjde `killed` (dřív správně `escaped`), kdežto kontrolní
průchod spustí oba po sobě v jednom procesu a projde. `--check-warm` to nepozná, protože teplý
i studený běh teď dají totéž; v rozporu je to i s anti-cílem v oddílu 3. Na celé unit sadě
klivo-cms se to, pokud je změřeno, neprojevilo (se stejnými limity všechny stavy totožné).
Rozvrh se v tomto kole nemění a omezení je popsané v README a v benchmarkovém dokumentu.
Kandidát na opravu, zatím nerozhodnutý: každý vynechaný test ověřit zvlášť ve vlastním procesu
(s jeho deklarovanými závislostmi) místo uvnitř jednoho kontrolního potomka.

**Opraveno (23. 12. 2026)** podle `2026-12-23-kontrola-vynechanych-testu-design.md` (commit `d47585f`):
každý vynechaný test, který vybírá nějaký mutant, se ověří sám v potomkovi bez aktivního mutanta, tak jak ho
pouštějí mutanti; jeho selhání ukončí běh kódem 2 se jménem testu. Výsledek na klivo-cms je
v `docs/benchmarks/2026-12-klivo-cms.md`, oddíl „Kontrola vynechaných testů: výsledek (23. 12. 2026)“.

### 5.3 Kontrolní průchod bez mutanta souběžně s mutanty

- Potomek bez mutanta dál spouští všechny testy, které plán vybírá, a jeho selhání dál ukončí
  běh kódem 2 se jmény testů a bez reportu.
- Nově se neodkládá start mutantů: potomek zabere jedno místo z `--jobs` a ostatní místa hned
  spouštějí mutanty. Při `--jobs=1` běží napřed sám, jako dnes.
- Výsledky mutantů, které doběhnou dřív než kontrola, se průběžně ukazují jako dnes. Když
  kontrola selže, zbylí potomci se ukončí a soubor s výsledky nevznikne.
- Běh neskončí úspěchem dřív, než kontrola doběhne.
- Časový limit kontrolního potomka se počítá ze záznamu, ne z délky zahřátí: desetinásobek
  součtu časů vybraných testů a režií jejich tříd, plus 60 s. Je záměrně štědrý: potomek teď
  běží vedle ostatních procesů a falešné vypršení by zahodilo celý běh, kdežto zaseknutý potomek
  stojí jen čekání. Strop limitu pro mutanty se na něj nevztahuje.
- Vypršení limitu kontrolního potomka je selhání kontroly: kód 2, žádný soubor s výsledky, žádný
  report ani souhrn z `RunCommand`. Platí to i tehdy, když už všichni mutanti doběhli.

### 5.4 Dvě nevysvětlená pozorování z pokusu

Před měřením výsledku je nutné je vysvětlit a zapsat do dokumentu s benchmarkem:

- Uprostřed fáze mutací je úsek asi 246 s skoro bez výsledků. Domněnka: 254 mutantů pokrytých
  testy delšími než strop limitu (10 s) čeká každý na limit; 254 × 10 s / 9 procesů vychází na
  282 s. Pokud se potvrdí, nic se neopravuje (Infection se chová stejně) a jde to do seznamu
  pro další plán.
- Mezi dvěma běhy fáze mutací se lišily stavy 2 ze 77 489 mutantů. Je třeba zjistit které a
  proč. Pokud jde o mutanty na hraně časového limitu, stačí to popsat. Jiná příčina je chyba:
  je-li oprava místní, opraví se v rámci této práce; není-li příčina nalezena nebo oprava není
  místní, zapíše se jako otevřený nález s reprodukcí a práce pokračuje body 5.1–5.3. Pro
  ověření v oddílu 6 se pak tyto pojmenované mutanty ze srovnání stavů vyjímají.
- Výsledky obou běhů z pokusu mohou být ve složce benchmarku (oddíl 6); pokud tam nejsou, je
  potřeba dvou nových běhů celé sady.

## 6. Ověření

Prostředí pro měření: kopie projektu a dřívější výstupy jsou v
`/private/tmp/claude-501/s/983026788199/scratchpad/klivo-bench/` (`app/` je kopie bez `.env`),
obrazy Dockeru už existují (`strain-bench-pcov-noxdebug`), postup je v `bench/README.md` a
`bench/run.sh`. S původním projektem v `~/maya-projects/klivo-cms` se nepracuje vůbec. Pokud
kopie nebo obrazy zmizí, práce se v bodě měření zastaví a zeptá se uživatele; nic je nenahrazuje.

„Totožný plán“ znamená: stejné zasažené body u každého testu, stejné stavy rozhodnuté předem a
stejné testy vybrané pro každého mutanta. Časy testů se lišit smějí.

- Vlastní testy projektu: každá forma značky a každé pravidlo pro volbu formy má test; test, že
  místní proměnná není vidět v `get_defined_vars()` instrumentované funkce; test generátoru a
  rekurze přes hranici testů; test souběžné kontroly (selhání kontroly ukončí běh i poté, co už
  doběhli mutanti; `--jobs=1`).
- Záznam (`recording.json`) na modulu Automations i na celé sadě: body, sondy potřebné pro plán
  a plán samotný jsou totožné se stavem před změnou. Rozdíl smí být jen v chybějících
  nepotřebných sondách a v pořadí.
- Stavy všech mutantů na Automations i na celé sadě jsou stejné jako před změnou (na celé sadě
  s výjimkou mutantů pojmenovaných podle 5.4).
- Automations: shoda stavů s Infection zůstává 100 %, `--check-warm` hlásí 0 rozdílů, hlavní
  čísla (mediány tří běhů, 1 a 9 procesů) se přeměří a zapíšou; dosavadní řádek zůstane jako
  označený starší.
- Celá sada: cíle z oddílu 3, rozpad podle fází přes `bench/phases.php`, aspoň dva běhy.

## 7. Co zůstává na staviteli

- Přesný tvar výrazů a jméno místní proměnné.
- Jak sdílet rozhodování o formě mezi průchody kompilátoru.
- Jak zařadit kontrolního potomka do smyčky `ForkRunner` (zvláštní záznam mezi živými potomky,
  nebo jiná cesta).
- Pořadí práce; doporučení: 5.4 první (levné, může odhalit chybu), pak 5.1, 5.2, 5.3, měření.
