# Rychlé mutační testování pro PHP – návrh

Datum: 2026-12-21
Stav: návrh ke schválení
Název nástroje: `php-strain` (repozitář), příkaz `strain`, jmenný prostor `Strain\`

## 1. Záměr a důvod

Mutační testování je nejpoctivější měřítko kvality testů, ale v PHP se málo používá,
protože je pomalé. Infection pro každého mutanta spouští nový PHP proces a znovu
startuje PHPUnit. U rychlých unit testů tak většinu času spotřebuje start, ne testy.

Chceme samostatný nástroj, který dá stejnou odpověď jako Infection řádově rychleji,
aby se mutační testování dalo pouštět při běžné práci a v CI na celém projektu,
ne jen na změněných řádcích.

Technika: všichni mutanti se vloží do kódu najednou jako přepínače („mutant
schemata“), proces s testy se spustí jednou a pro každého mutanta se jen forkne.

## 2. Co ukázal prototyp

Zahazovací prototyp na modulu Automations projektu klivo-cms (65 souborů,
6 426 řádků, 299 unit testů), PHP 8.4, PHPUnit 11.5, Docker na macOS, 12 typů mutací
shodných na obou stranách:

| | Infection 0.35.16 | Prototyp |
|---|---|---|
| Pokrytých mutantů | 289 | 337 |
| Jeden proces, celkem | 25 s | asi 2,8 s |
| Devět procesů, celkem | 11 s | asi 1,3 s |
| Čas na mutanta, jeden proces | 86 ms | 6,2 ms |

- Shoda výsledků: 274 z 283 mutantů na stejných místech. Zbylých devět rozdílů
  vysvětlují dvě věci: Infection počítá PHP varování jako zabití (prototyp ne)
  a prototyp měří pokrytí po výrazech, ne po řádcích.
- Zahřátí rodičovského procesu (jeden běh všech testů před prvním forkem) snížilo
  čas na mutanta z 18,5 ms na 6,2 ms. Výsledky se zahřátím a bez něj byly totožné.
- Prototyp nepotřeboval Xdebug ani pcov.
- Prototyp neověřil: integrační testy s databází, víc než 12 typů mutací, celý projekt.

Prototyp se nepřebírá. Kód nástroje se píše znovu podle tohoto návrhu.

## 3. Cíle

1. Na unit testech s lehkým startem být celkově aspoň 8× rychlejší než Infection
   se stejnou sadou mutací a stejným počtem procesů. Přesná definice měření je v kap. 8.
2. Dávat stejné výsledky jako Infection ve srovnávacím režimu (kap. 7.4):
   - nástroj vygeneruje aspoň 99 % mutantů, které vygeneruje Infection a které jdou
     zapsat přepínačem, a žádné navíc,
   - na těchto mutantech je shoda výsledku aspoň 99 %,
   - každý zbylý rozdíl je vysvětlený a zdokumentovaný.
3. Jít nasadit místo Infection bez přepisování nastavení: číst `infection.json5`,
   přijímat jeho hlavní přepínače příkazové řádky, vydávat jeho formáty reportů.
4. Nepotřebovat ovladač pokrytí (Xdebug, pcov).
5. Nezasahovat do projektu: přepsaný kód žije jen v cache složce nástroje.

## 4. Mimo rozsah první verze

- Windows (není `fork`).
- Jiné testovací frameworky než PHPUnit 11 a 12 (Pest, Codeception, Nette Tester).
- Zaručená podpora integračních testů s databází a dalšími sdílenými prostředky.
  První verze je nabízí „na vlastní riziko“ s háčky kolem forku (kap. 7.5).
- Vlastní PHP extension mutující opkódy (dřívější „cesta B“). Přijde, až bude
  změřeno, že režie přepínačů nebo `pcntl` vadí.
- Zabíjení mutantů statickou analýzou (PHPStan), cache výsledků mezi běhy.
- Mutace, které nejdou zapsat přepínačem (kap. 7.2). První verze je přeskočí a nahlásí.

## 5. Čemu se vyhnout

- Tiše jiné mutační skóre než Infection. Každý systematický rozdíl musí být vidět
  ve výstupu (počet přeskočených mutantů, jiná definice pokrytí).
- Nutnost upravovat testy nebo kód projektu, aby nástroj fungoval.
- Falešně zabití nebo přeživší mutanti kvůli stavu přenesenému mezi testy.
- Závislosti nástroje, které se poperou se závislostmi projektu.

## 6. Omezení

- PHP 8.3 a novější (vyžaduje to Infection 0.35.16, použitý jako knihovna), CLI, s rozšířeními `pcntl` a `posix`. Linux a macOS.
  (Minimální verze PHP je moje volba podle požadavků Infection a PHPUnit 11.)
- PHPUnit 11 a 12. Běh jednotlivých testů uvnitř procesu stojí na vnitřním API
  PHPUnit, které se mezi verzemi mění.
- `pcntl` v běžných vývojových Docker image často chybí (v klivo-cms chyběl),
  nástroj to musí při startu srozumitelně ohlásit i s návodem.

## 7. Návrh

### 7.1 Přístupy

Zvažovali jsme tři cesty:

- **A. Přepis zdrojového kódu s přepínači, bez extensionu.** Stačí PHP a `pcntl`.
  Rychle postavitelné, měřitelné. Kód nabobtná a některé mutace takhle zapsat nejdou.
- **B. Extension mutující opkódy.** Zdroják se nepřepisuje, neaktivní mutanti nic
  nestojí. Výrazně víc práce v C a riziko kolem opcache a ZTS buildů.
- **C. Postupně: nejdřív A, potom případně B.**

Vybrána cesta **C**, první verze je tedy **A**. Důvod: největší riziko je v napojení
na testovací framework a v bezpečnosti forku, ne v enginu, a to se dá ověřit bez
extensionu. Prototyp to potvrdil.

Druhé rozhodnutí: **samostatný nástroj kompatibilní s Infection**, ne rychlý režim
uvnitř Infection. Důvod: plná kontrola nad architekturou, která je postavená kolem
jednoho procesu, zatímco Infection kolem procesu na mutanta.

Jazyk je PHP. Orchestrace musí běžet uvnitř PHP procesu s testy, Rust by tu nepomohl.

### 7.2 Části nástroje

Nástroj má tři části s oddělenými závislostmi:

1. **Překladač** – ze zdrojových souborů vyrobí přepsané soubory s přepínači a seznam
   mutantů. Závisí na `nikic/php-parser` a na mutátorech z Infection. Běží ve vlastním
   procesu, aby se jeho závislosti nepotkaly se závislostmi projektu.
2. **Běhová část** – malý kód bez závislostí, který se načte do procesu s testy:
   přepínač mutantů, záznam dosažených míst, podstrčení přepsaných souborů,
   spouštění testů a fork.
3. **Řídicí část (CLI)** – čte konfiguraci, pouští překladač a běhovou část,
   skládá výsledky a píše reporty.

**Přepínač.** Každé mutovatelné místo dostane číslo. Výraz se přepíše na
`(\M::$id === N ? <mutovaný> : <původní>)`, příkaz na `if (\M::$id === N) {…} else {…}`.
Víc mutantů jednoho místa se sloučí do jednoho větvení.

**Vnořené mutace.** Mutovaná větev obsahuje původní podvýrazy *bez* přepínačů
(aktivní je vždy jen jeden mutant, takže vnitřní přepínače v ní nemají smysl).
Tím velikost kódu roste lineárně s hloubkou, ne exponenciálně jako v prototypu.

**Mutace, které přepínačem zapsat nejdou.** Výchozí hodnoty parametrů, konstanty,
výchozí hodnoty vlastností, argumenty atributů, změny viditelnosti a signatur.
První verze je negeneruje a v souhrnu uvede jejich počet podle typu. (Moje volba;
alternativou je pomalá cesta přes samostatný proces, ta může přijít později.)

**Mutátory.** Přebírají se z Infection jako knihovny: jeho mutátory mají rozhraní
`canMutate(Node)` a `mutate(Node): iterable<Node>` nad uzly php-parseru (ověřeno
ve verzi 0.35.16, 179 tříd). Překladač je zavolá a výsledek zabalí do přepínače.
Tím sedí názvy mutátorů, profily i nastavení s Infection. Verze Infection se
připíná napevno a přístup k ní jde přes jednu adaptérovou vrstvu, protože jeho
vnitřní třídy nejsou veřejné API. Licence Infection (má být BSD-3-Clause) se musí
před přidáním závislosti ověřit.

Protože o tom, co se mutuje, rozhoduje `canMutate` z Infection včetně jeho filtrů,
má množina mutantů vyjít stejná jako v Infection, až na ty nezapsatelné přepínačem.
(Prototyp měl mutátory vlastní a zjednodušené, proto vygeneroval i mutanty, které
Infection vynechal.)

**Rozsah mutátorů v první verzi** (moje volba): všechny mutátory z profilu `@default`
Infection, které jdou zapsat přepínačem. Dodávají se po etapách; první etapa je
dvanáct mutátorů z prototypu plus zbytek rodin aritmetika, porovnání, logické
operátory a návratové hodnoty. Mutátor, který ještě není hotový, se chová jako
nezapsatelný: negeneruje se a je v souhrnu.

**Jméno přepínací třídy.** `\M` je jen zápis v tomto dokumentu. Skutečné jméno musí
být takové, aby se nesrazilo s kódem projektu.

**Podstrčení přepsaných souborů.** Běhová část zaregistruje obal nad `file://`,
který při `include` souboru ze zdrojových složek vrátí obsah přepsaného souboru
z cache. Cesta souboru zůstává původní, takže `__FILE__`, `__DIR__` a reflexe
fungují beze změny. (Prototyp to dělal vlastním autoloaderem, to obecně nestačí.)

**Cache překladu.** Přepsané soubory se ukládají podle hashe obsahu zdrojáku
a nastavení mutátorů. Nezměněný soubor se nepřekládá znovu.

### 7.3 Průběh jednoho běhu

1. **Překlad.** Pro každý zdrojový soubor vzniknou dvě varianty: záznamová
   (přepínač volá záznam a vrací „nemutovat“) a mutační (přepínač porovnává číslo).
2. **Záznamový běh** (jeden proces, záznamová varianta). Pustí všechny testy,
   ověří, že procházejí, změří jejich trvání a pro každý test zapíše, kterých
   mutovatelných míst dosáhl. Když testy neprojdou, nástroj skončí chybou jako Infection.
3. **Mutační běh** (jeden rodičovský proces, mutační varianta).
   - Rodič načte PHPUnit, sestaví testy podle `phpunit.xml` stejně jako PHPUnit
     a jednou je všechny pustí na zahřátí. Pak je sestaví znovu, aby potomci
     dostali čerstvé objekty testů.
   - Pro každého pokrytého mutanta rodič forkne potomka. Potomek zapne číslo mutanta,
     pustí jen testy, které místa dosáhly, a skončí při prvním selhání.
     Výsledek vrátí návratovým kódem.
   - Rodič drží nejvýš tolik potomků, kolik je nastaveno vláken.
4. **Vyhodnocení a reporty.**

**Zrnitost a pořadí testů v potomkovi** (moje volba):
- Pokrytí se eviduje po testovacích metodách včetně sady dat z data provideru.
- Potomek pouští testy po třídách, aby proběhly i přípravy na úrovni třídy
  (`setUpBeforeClass` a spol.). Prototyp je pouštěl jednotlivě a tyhle přípravy
  by vynechal. Třídy jdou od nejrychlejší, uvnitř třídy zůstává původní pořadí.
- Test se závislostí (`#[Depends]`) se pouští i s testy, na kterých závisí.
- Závislost na pořadí napříč třídami se nepodporuje; odhalí ji kontrolní režim (kap. 7.5).

**Kód, který běží už v rodiči.** Data providery, kód spouštěný při načtení souboru
a bootstrap proběhnou před forkem, tedy bez aktivního mutanta. Infection je mutuje,
protože pro každého mutanta startuje nový proces. Záznamový běh proto rozlišuje,
jestli bylo místo dosaženo uvnitř testu, nebo jen mimo něj. Mutanti dosažení jen
mimo test dostanou vlastní stav „mimo dosah rychlého režimu“, netestují se
a souhrn uvádí jejich počet. (Moje volba pro první verzi.)

### 7.4 Kdy je mutant zabitý

- **Zabitý:** některý test selže nebo skončí chybou; potomek spadne na fatální chybu;
  kód zavolá `exit`.
- **Časový limit:** potomek nedoběhne v limitu. Limit je násobek naměřeného trvání
  pokrývajících testů plus pevná rezerva, nejvýš hodnota `timeout` z konfigurace.
  Hlídá ho budík v potomkovi a pojistka v rodiči.
- **Přežil:** všechny pokrývající testy prošly.
- **Nepokrytý:** žádný test místa nedosáhl.
- Varování, „riskantní“ testy a podobné stavy se řídí stejnými pravidly jako
  v Infection (ten u varování hlásí zabití), aby skóre sedělo.

**Dva způsoby počítání** (moje volba):
- **Srovnávací (výchozí).** Počítá jako Infection, po řádcích: mutant na řádku,
  který některý test spustil, je pokrytý, i když se k samotnému výrazu žádný test
  nedostal. Takový mutant se netestuje a rovnou se počítá jako „přežil“, protože
  ho nic zabít nemůže. Záznamový běh kvůli tomu eviduje i dosažené řádky.
  V tomhle režimu se vyhodnocují `minMsi`, `minCoveredMsi`, návratový kód
  a cíl shody z kap. 3, aby stávající prahy v CI platily beze změny.
- **Přesný (volitelný).** Počítá po výrazech: mutant, k jehož výrazu se žádný test
  nedostal, je „nepokrytý“. Souhrn ukazuje obě skóre vedle sebe.

Mutanti přeskočení jako nezapsatelní nebo mimo dosah rychlého režimu se do skóre
nepočítají a souhrn to uvádí, protože skóre se tím od Infection může lišit.

### 7.5 Izolace a bezpečnost forku

- Fork dává každému mutantovi vlastní kopii paměti. Stav se mezi mutanty nepřenáší.
- **Stav ze zahřátí** se do potomků přenáší (statické cache, singletony). V prototypu
  to výsledky nezměnilo, obecně může. Proto existuje přepínač, který zahřátí vypne,
  a kontrolní režim, který pustí běh oběma způsoby a nahlásí mutanty s rozdílným výsledkem.
- **Sdílené prostředky** otevřené před forkem (databázová připojení, sokety, soubory)
  by potomci sdíleli. Konfigurace proto nabízí háčky „před forkem“ a „po forku“,
  kde si projekt připojení zavře a znovu otevře. Bez nich je podpora testů
  s databází bez záruky.
- Testy označené pro běh v odděleném procesu první verze pouští pomalou cestou
  PHPUnit, nebo je nahlásí jako nepodporované, podle toho, co vyjde jednodušeji.
- Výstup potomků se zahazuje, aby nerozbil výstup nástroje.

### 7.6 Kompatibilita s Infection

- **Konfigurace:** čte `infection.json5` (a `.json`, `.dist` varianty): zdrojové
  složky a výjimky, profily a nastavení mutátorů včetně ignorování, `minMsi`,
  `minCoveredMsi`, `timeout`, `threads`, cesty k PHPUnit a jeho konfiguraci, `logs`.
  Neznámé nebo nepodporované klíče ohlásí varováním, nespadne na nich.
- **Příkazová řádka:** `--threads`, `--min-msi`, `--min-covered-msi`, `--filter`,
  `--git-diff-lines`, `--git-diff-filter`, `--show-mutations`, `--configuration`,
  `--no-progress`. Návratové kódy jako Infection.
- **Reporty:** souhrn do konzole, textový log, JSON ve tvaru Infection, JSON podle
  schématu Stryker (a z něj HTML report), anotace pro GitHub. První verze musí mít
  konzoli, JSON Infection a Stryker JSON; ostatní podle času.
- **Anotace v kódu:** `@infection-ignore-all` a ignorování podle regulárního výrazu.

### 7.7 Distribuce

Composer balíček pro vývoj. Běhová část je bez závislostí. Překladač s php-parserem
a mutátory Infection běží odděleně; jestli jako zabalený archiv s přejmenovanými
jmennými prostory, nebo jen jako samostatný proces s vlastním autoloadem, je na staviteli.

## 8. Ověření

- **Rychlost:** opakovatelný benchmark proti Infection. Měří se celkový čas od
  spuštění po report: u nástroje včetně překladu s prázdnou cache a záznamového
  běhu, u Infection včetně jeho úvodního běhu s pokrytím. Stejná sada mutátorů,
  stejný počet procesů, medián ze tří běhů.
  - Modul Automations klivo-cms: cíl 8× je závazný.
  - Celá unit sada klivo-cms (7 066 testů): změří se a nahlásí. Pod 5× je to
    nález k rozhodnutí, ne automatický neúspěch, protože pevná cena záznamového
    a zahřívacího běhu na velké sadě zatím není změřená.
- **Prostředí benchmarku:** vlastní Docker image v repozitáři nástroje, odvozený
  od PHP image s přidaným `pcntl`, nad kopií projektu. Do klivo-cms ani do jeho
  image se nezasahuje.
- **Shoda:** skript, který porovná výsledky obou nástrojů mutant po mutantovi
  (soubor, řádek, mutátor) a vypíše rozdíly. Cíl z kap. 3 bod 2. Běží v CI nástroje
  nad několika veřejnými projekty s PHPUnit.
- **Vlastní testy nástroje:** každý podporovaný mutátor má test, že přepsaný kód
  se při vypnutém přepínači chová jako původní a při zapnutém jako mutant z Infection.
- **Kontrola zahřátí:** režim z kap. 7.5 jako součást benchmarku.

## 9. Co je ponecháno staviteli

- Vnitřní členění tříd, formát cache a seznamu mutantů.
- Způsob předávání výsledků z potomků (návratový kód stačil, roura je možnost).
- Knihovna pro příkazovou řádku a vykreslení průběhu.
- Přesný tvar háčků kolem forku.
- Pořadí, v jakém se přidávají mutátory nad rámec dvanácti z prototypu.

## 10. Otevřené body, které nebrání začátku

- Jméno dodavatele v Composer balíčku (`<dodavatel>/strain`) a licence, pod kterou
  nástroj vyjde. Dostupnost jména `php-strain` na GitHubu a `strain` na Packagistu
  je potřeba ověřit před zveřejněním.
- Staví se ve složce `/Users/maya/maya-system/php-strain`; přejmenování složky na
  `php-strain` je na uživateli.
- Kdy a jestli přidat pomalou cestu pro mutace, které nejdou zapsat přepínačem.
- Podpora Pestu (stojí na PHPUnit, mělo by to být levné rozšíření).
