# Kontrola testů vynechaných ze zahřátí – návrh

Datum: 2026-12-23. Navazuje na `2026-12-22-levnejsi-zaznam-a-start-design.md` (kap. 5.2 a 5.3) a opravuje
vadu, kterou našla závěrečná kontrola druhého plánu.

## 1. Záměr a proč

Zahřátí od druhého plánu nepouští testy, které v záznamu trvaly déle než 1 s, testy na nich závislé a celé
třídy s přípravou delší než 1 s. Když takový test potřebuje stav, který mu připravil jiný test, a nemá tu
závislost deklarovanou (`#[Depends]` / `@depends`), v procesu mutanta běží bez něj a selže sám od sebe.
Mutant se pak nahlásí jako `killed`, i když ho nic nezabilo. Běh skončí kódem 0.

Dnes to nezachytí nic:

- Kontrola bez mutanta pouští všechny vybrané testy popořadě v jednom procesu, takže závislost je splněná.
- `--check-warm` vidí shodu, protože zahřátý i studený běh selžou stejně.

Tichý špatný stav mutanta je to, co první i druhý návrh označují za nepřípustné. Cílem je udělat z něj
hlasitý konec běhu se jménem testu.

Reprodukce (z kontroly, `final-review.md`): dva testy po 1,1 s v jedné třídě, druhý čte statickou proměnnou,
kterou nastavil první. Mutant `>` → `>=`, který test zabít nemůže, vyjde `killed`. Před druhým plánem vyšel
správně `escaped`.

## 2. Cíle, ne-cíle, čemu se vyhnout

**Cíle**

- Test vynechaný ze zahřátí, který bez aktivního mutanta neprojde tak, jak ho pouštějí mutanti, ukončí běh
  kódem 2, bez `results.json` a bez reportu. Hláška test jmenuje a říká, co s tím.
- Cíle druhého plánu dál platí: první výsledek do 30 s od začátku mutační fáze.
- Na acme-cms se stavy mutantů nezmění (při stejných časových limitech), plán a body zůstanou totožné.

**Ne-cíle**

- `--no-warm` se nemění. Bez zahřátí se neověřuje nic a nedeklarovaná závislost tam dává špatné stavy
  u libovolného testu; tak to bylo už v prvním plánu. Patří to do samostatné úvahy.
- Neopravuje se sada uživatele: nástroj závislost nehádá a testy navíc do procesu mutanta nepřidává.
- Nemění se práh 1 s, číslování mutantů, záznam ani výběr testů pro mutanty.

**Čemu se vyhnout**

- Kontrola, která vadu zakryje místo nahlášení (stav by pak závisel na tom, jestli je zahřátí zapnuté).
- Úspěšný konec běhu, dokud některá kontrola ještě běží nebo neskončila výsledkem.

## 3. Přístupy

**A. Každý vynechaný test ověřit zvlášť (zvoleno).** Pro každý vynechaný test, který si vybral aspoň jeden
mutant, se spustí vlastní proces bez aktivního mutanta. Pouští přesně to, co by pustil mutant pokrytý jen
tímto testem: test a jeho deklarované závislosti, ve stejném pořadí, jak je skládá `MutationPlan`. Kontrola
bez mutanta si nechá jen testy, které zahřátí pustilo. Součet práce je stejný jako dnes, jen rozdělený do
víc procesů.

**B. Totéž a kontrolu bez mutanta nechat celou.** Vynechané testy by běžely dvakrát: jednou zvlášť a jednou
popořadě se všemi. Na papíře silnější, ale pořadí „všechny za sebou“ už ověřil záznamový běh, který by při
selhání skončil dřív. Na acme-cms by to stálo zhruba 180–240 s procesorového času navíc.

**C. Dvoustupňové zahřátí.** Druhý rodičovský proces by pomalé testy dozahřál a mutanti pokrytí pomalými
testy by se větvili z něj. Vrátí chování před druhým plánem, tedy vadu zakryje (a s `--no-warm` zůstane).
Dva rodiče sdílející sloty procesů jsou navíc výrazně složitější.

**D. Nechat zdokumentované omezení.** Současný stav. Odporuje kap. 3 druhého návrhu.

Volím A: hlásí vadu, nic nestojí navíc a je nejmenší změnou.

## 4. Návrh

### 4.1 Co se pouští

- **Kontroly jednotlivých testů.** Jedna na každý test, který zahřátí vynechalo a který je ve výběru aspoň
  jednoho mutanta. Proces má `M::$id = 0` a pouští třídu testu s testy `[závislosti…, test]`.
- **Kontrola bez mutanta** (dnešní „null mutant“) pouští už jen vybrané testy, které zahřátí pustilo.
  Když žádný takový není, nespustí se.
- Bez zahřátí (`--no-warm`) se nepouští žádná z nich, jako dnes.

### 4.2 Rozvrh

- Kontroly se řadí před mutanty a berou sloty `--jobs` jako mutanti.
- Při `--jobs` ≥ 2 zůstává jeden slot vždy mutantům, aby první výsledek nečekal na pomalý test.
  Při `--jobs=1` běží kontroly první, jedna po druhé, a mutanti až po nich.
- Výsledky mutantů se hlásí průběžně jako dnes. Běh neskončí, dokud neskončily všechny kontroly.
- Selhání, vypršení nebo chybějící výsledek kterékoli kontroly: zbylé procesy se ukončí, běh končí
  kódem 2, `results.json` ani report nevznikne. Stejná cesta jako dnes u kontroly bez mutanta.

### 4.3 Časový limit kontroly

Stejné pravidlo jako u kontroly bez mutanta, jen na menší množině: 10 × (zaznamenaný čas testu a jeho
závislostí + příprava třídy) + 60 s.

### 4.4 Hláška

Selhání kontroly jednotlivého testu jmenuje test a říká: test v záznamovém běhu prošel, ale sám (se svými
deklarovanými závislostmi) bez aktivního mutanta neprojde; nejspíš závisí na jiném testu bez deklarace;
deklarujte závislost přes `#[Depends]`. Neradí `--no-warm`.

Když test selže stejně i jinde (třeba kvůli mutované variantě kódu, ne kvůli pořadí), hláška to nerozliší;
říká „nejspíš“. Rozlišení by stálo další běh a nemění, co má uživatel udělat jako první.

### 4.5 Co se uklidí

- Rozlišení „test zahřátý / vynechaný“ uvnitř kontroly bez mutanta (přidané opravou 23. 12.) ztrácí smysl,
  protože vynechané testy v ní už neběží. Zjednoduší se.
- Poznámky o známém omezení v `README.md`, v dokumentu s měřením a v kap. 5.2 druhého návrhu se přepíšou
  na popis kontroly.

## 5. Co to stojí na acme-cms

Spočítáno ze záznamu měřeného běhu (`task7/unit-1/recording.json`), neměřeno během:

- Zahřátí vynechává 7 testů z 7 038, ve dvou třídách (`SkeletonInvariantsTest` 2 ze 3,
  `OnePageInvariantsTest` 5 z 5). Žádný nemá deklarované závislosti, příprava tříd je zanedbatelná.
- Jejich zaznamenaný čas je 239 s z 249 s celé sady; nejdelší má 138 s. Jsou to časy záznamové varianty;
  mutovaná varianta bývala asi o čtvrtinu rychlejší.
- Dnešní kontrola bez mutanta tedy skoro celá sestává z těchto sedmi testů. Po změně poběží v sedmi
  procesech vedle sebe a kontrola zbylých 7 031 testů zabere kolem 10 s. Práce celkem stejně, nejdelší
  kus zhruba poloviční. Čekám stejný nebo o něco kratší celkový čas; ověří to měření.
- Že těch sedm testů samo projde, naznačuje dosavadní měření: mutanti pokrytí jen jimi vyšli stejně jako
  ve výchozím stavu, kde je zahřátí pouštělo.

Kde to může být drahé (mimo acme-cms): rychlé testy závislé na pomalém platí pomalý test každý znovu,
a ve třídě s přípravou nad 1 s platí přípravu každý test. Stejnou cenu ale platí i každý mutant pokrytý
takovým testem, takže kontrola stojí nanejvýš tolik co stejný počet mutantů.

**Oprava (23. 12. 2026, po závěrečné revizi):** tahle mez neplatí, když je ve třídě s drahou přípravou víc
testů než mutantů. Každá kontrola platí přípravu třídy znovu, kdežto mutant pokrytý všemi těmi testy ji
platí jednou: 200 testů pod `setUpBeforeClass` 5 s stojí 1000 s kontrol, kde dřívější kontrola bez mutanta
stála 5 s. Deklarovaný řetěz k vynechaných testů pustí v kontrolách k(k+1)/2 testů. Naráz navíc běží až
`jobs − 1` nejpomalejších testů, takže roste i špička paměti. Nic z toho změřené není (viz
`docs/benchmarks/2026-12-private-project.md`, oddíl „Náklady kontrol, které změřené nejsou“).

## 6. Ověření

- Fixture s reprodukcí z kap. 1: běh končí kódem 2, hláška jmenuje druhý test, `results.json` nevznikne.
- Táž fixture s deklarovanou závislostí: běh projde a mutant vyjde `escaped`.
- Vynechaný test, který sám projde: běh projde, stavy stejné jako s `--warm-max-test` nad jeho časem.
- `--jobs=1`: kontroly běží po jedné, žádný druhý souběžný proces, žádné uváznutí.
- Kontrola, která vyprší nebo skončí bez výsledku poté, co mutanti doběhli: kód 2, žádný `results.json`.
- acme-cms, celá unit sada, 9 procesů: ověřovací běh se stejnými limity dá stavy totožné s výchozím
  stavem (`bench/same-run.php`); jeden měřený běh s rozpadem fází proti 837 / 849 s; první výsledek
  do 30 s.

## 7. Ponecháno na staviteli

- Jak jsou kontroly v `ForkRunner` reprezentované (záporná id, zvláštní fronta) a jak se dělí kód
  s kontrolou bez mutanta.
- Přesné znění hlášek (anglicky, jako ostatní).
- Pořadí kontrol ve frontě (navrhuji od nejdelší, aby konec běhu nečekal na poslední z nich).
