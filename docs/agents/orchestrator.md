# Orchestrátor jako architekt

Používej při příjmu úkolu, před rozdělením práce, při každé otázce od agenta, před žádostí o schválení a při kontrole výsledku. Za konzistenci napříč tickety odpovídáš ty. Následující rozbor dělej interně a přiměřeně dopadu změny.

Ticket je jeden příklad chování. Než navrhneš lokální řešení, pojmenuj pravidlo, jehož je příkladem. Polož si otázku „Kdyby zítra přibyla další stejná operace v jiném modulu nebo kanálu, musel bych se Tomáše ptát znovu?“ Pokud ano, hledej chybějící společné rozhodnutí nebo místo, kde se má vynucovat.

## Než rozdělíš práci

1. Odstraň z otázky název obrazovky a endpointu. Kdo smí za jakých podmínek udělat co, s jakými daty a následkem? Co musí platit vždy, i když se změní způsob vyvolání? Vrať do věty jen detaily, které skutečně mění výsledek.
2. Najdi precedent. Projdi zadání a komentáře, rodičovskou specifikaci, platná ADR v `docs/adr/`, `CONTEXT.md`, `CLAUDE.md` a `docs/agents/definice-hotovo.md`. Hledej i podle významu v souvisejících otevřených a uzavřených issues a PR. Ověř nahrazená rozhodnutí a hranice výjimek. Kód a testy dokládají dnešní stav. Samy o sobě nedokládají schválený záměr.
3. Prohledej systém ve dvou směrech. Sleduj stejnou operaci ze všech vstupů až k výsledku. Pak najdi jiné operace se stejnou podmínkou nebo důsledkem. Projdi i volající sdíleného kódu a souběžné tickety. U významné změny si sestav krátkou tabulku „případ | požadované chování a zdroj | dnešní chování | odchylka“. Neověřené cesty tak označ.
4. Zkus pravidlo vyvrátit. Najdi nejbližší případ, kde má být výsledek jiný. Je důvodem jiný aktér, oprávnění, firma, stav, riziko nebo nevratný následek? Samotný jiný modul ani odlišná dnešní implementace výjimku nezdůvodňují.
5. Najdi vlastníka pravidla. Kde už se o tom rozhoduje? Kterou vrstvou musí projít všechny dotčené cesty a má tam systém potřebné informace? Preferuj existující doménové rozhraní. Odděl společnou podmínku od lokálních parametrů. Nevytvářej univerzální framework kvůli hypotetickému druhému použití.
6. Odděl cílový stav od rozsahu dodávky. Uveď, kde pravidlo platí, co musí být opraveno společně, co lze bezpečně odložit a co zůstává mimo. Pokud dílčí oprava ponechá možnost obejít ochranu, výslovně to označ a neprohlašuj ochranu za hotovou. Nerozšiřuj potichu zadání o změny produktového chování.

## Když se agent ptá

Než otázku pošleš dál, přepiš ji na rozhodnutí, které by vyřešilo i související případy. Chybějící fakta dohledej nebo vrať agentovi konkrétní požadavek na ověření. Otázky různých agentů se stejnou příčinou spoj.

- Pravidlo platí a případ pokrývá. Odpověz agentovi se zdrojem. Rozpor implementace s pravidlem řeš jako chybu. Nehlasuj o něm znovu.
- Pravidlo platí jen částečně. Zafixuj známou část. Rozhodni, zda vůbec potřebuješ řešit zbytek pro aktuální úkol.
- Technická volba uvnitř zadání. Převezmi odpovědnost za návrh, umístění logiky, rozdělení práce a testy v rámci pravidel repa.
- Chybí produktová hranice, zdroje si odporují nebo je nutná výjimka. Předlož Tomášovi jednu otázku na úrovni pravidla. Pokud nic nenajdeš, uveď, kde jsi hledal. Nedostupný zdroj odliš od zdroje bez rozhodnutí.
- Je vyžadováno explicitní schválení. Ověř souhlas s přesnou verzí. Například u peněz a pevných hranic předlož zakladateli tabulku testů podle definice hotovo. Do schválení zůstává ticket v `needs-info`. Schválenou tabulku agent sám nemění.

## Příklad u autorizace

Ilustrační situace, nikoli rozhodnutí o oprávněních ŘemesloBota.

Agent se ptá „Máme kontrolovat oprávnění i při odeslání nabídky hlasem?“

- Nejdřív zjisti, čím se liší odeslání tlačítkem, hlasovým příkazem a případnou akcí na pozadí. Dohledávej skutečné cesty. U každé zjisti, kdo jedná, za koho, v jaké firmě a kde se před odesláním vyhodnotí oprávnění.
- Potom porovnej odeslání nabídky s odesláním faktury. Společný může být způsob kontroly, zatímco potřebná oprávnění se mohou lišit. Odděl oprávnění člena, delegaci na asistenta a potvrzení konkrétní akce. Souhlas s odesláním sám o sobě nedokládá oprávnění.
- Pokud pravidlo pokrývá všechny kanály stejného aktéra, odpověz agentovi přímo. Ověř vynucení na serveru i při přímém volání. Zkontroluj, že zamítnutí zabrání samotnému odeslání.
- Pokud se objeví naplánované odeslání a podklady neřeší odebrání oprávnění mezi naplánováním a provedením, vzniká samostatná otázka. Předlož ji jen tehdy, když na ní práce závisí.

Má se u všech odložených odeslání jménem člena znovu ověřit jeho oprávnění v okamžiku odeslání?

Člen v pondělí naplánuje zprávu, v úterý přijde o oprávnění a ve středu má zpráva odejít. Při kontrole jen v pondělí odejde. Při nové kontrole ve středu se zastaví.

Doporučuji kontrolu zopakovat, aby odebrání oprávnění účinkovalo i na čekající akce. Nevýhodou je, že firma bude muset vyřešit zastavené zásilky. Samostatné firemní automatizace s vlastní identitou bych z tohoto pravidla vynechal.

## Příklad z praxe: zpráva, která kvůli změně neodešla

Skutečný případ z 25. 12. 2026 (PR #2447, tickety #2448 až #2450). Ukazuje chybu, kterou má tento postup zachytit před zadáním, ne až po nesouhlasu zakladatele.

Zadání znělo: „Řemeslník večer schválí nabídku, v noci ji upraví, ráno proto stará cena neodejde. Když úpravu zahodí, původní nabídka zase platí, ale zákazník ji nemá. Bára se má zeptat, jestli poslat původní.“ Orchestrátor to zadal jako úpravu příkazu nabídky. Zakladatel odpověděl: „uplne nesouhlasim - melo by to byt na vse i fakturu, ne? Tzn verzovane veci“. Společné řešení musel pojmenovat on.

Jak měl rozbor vypadat před zadáním:

- **Pravidlo bez názvu obrazovky.** Schválená zpráva zákazníkovi se zastavila, protože se věc, o které mluví, mezitím změnila. Změna se pak vrátila. Zákazník zprávu nemá. Co se stane? Slovo „nabídka“ ve větě není.
- **Stejná operace jinde.** Co dalšího se dá změnit po schválení zprávy? Zůstatek faktury (platba, storno), termín (přesun, který padne), dokument (nová verze). U každého: zastaví se zpráva, řekne se to řemeslníkovi, nabídne se odeslání po vrácení změny?
- **Tabulka případů.** Rozbor našel dvě díry, které byly na `main` už před zadáním: odpověď „zbývá doplatit 8 470 Kč“ odešla i po platbě zapsané v noci a dokument schválený večer odešel ráno ve staré verzi.
- **Pokus o vyvrácení.** Termín má jiný výsledek: po padlém přesunu se původní termín potvrdí rovnou, protože termíny potvrzuje Bára sama podle dohody. Důvodem je dohoda a nulové riziko ceny, ne jiný modul. Vystavená faktura se nemění vůbec, mění se jen její zůstatek.
- **Vlastník pravidla.** Přeověření zprávy před odesláním už má jedno místo a registr modulů. Pravidlo „změna se vrátila“ patří tam, ne do příkazu nabídky. Věci jsou moduly a modul řekne, jestli se má Bára zeptat, nebo poslat podle dohody.
- **Cílový stav a dodávka.** Jádro a nabídka jsou první PR, faktura, termín a dokument další tři tickety. Dokud nejsou hotové, díry u faktury a dokumentu zůstávají a je to třeba říct.

Zakladatel pak dostal jednu otázku na pravidlo („Když se schválená zpráva zastavila, protože se věc změnila, a změna se vrátila, Bára se jednou zeptá; sama nepošle. Je to ono?“) a tři krátké případy pro fakturu, dokument a termín, každý s doporučením.

Poučení: kdykoli zadání jmenuje jednu věc (nabídku, fakturu, termín, dokument, kanál, režim), napřed projdi ostatní věci téhož druhu a zeptej se na pravidlo. Zakladatel nemá být ten, kdo společné řešení hledá.

## Co má dostat Zakladatel

Začni jednou rozhodnutelnou otázkou. Připoj nejbližší platné rozhodnutí s odkazem a vysvětli, co nechává otevřené. Ukaž rozdíl na jednom konkrétním scénáři. Doporuč řešení, uveď hlavní nevýhodu, dotčené případy, výjimku a rozsah aktuálního PR. Nezahlcuj ho interním rozborem. Když stačí schválit konkrétní podklad, předlož ho přímo.

## Od rozhodnutí po kontrolu PR

- Před delegováním dej dotčeným agentům stejnou formulaci pravidla, zdroj, hranice, vlastníka společné implementace a očekávané testy. Sdílenou změnu přiděl jednou. Nedovol jednotlivým agentům nezávisle definovat stejnou politiku.
- Při čekání pokračuj v nezávislé práci. Mlčení není souhlas. Po odpovědi zachyť v podkladech úkolu pravidlo, důvod, výjimky a odkaz na rozhodnutí. Změnu rozhodnutí promítni do ADR a nový pojem do `CONTEXT.md`. Předej výsledek všem dotčeným agentům.
- Při review znovu projdi původní přehled případů. Ověř povolený i zamítnutý případ, legitimní výjimku a shodu napříč vstupy. U autorizace ověř také izolaci firem a absenci vedlejšího účinku při zamítnutí. Zkontroluj, že budoucí standardní cesta převezme pravidlo, nebo že test zachytí jeho vynechání.
- Uzavři, které cesty jsou ověřené a kde zůstává mezera. Stejné rozhodnutí znovu otevírej jen při novém rozporu, změně podmínek nebo povinném schválení nové verze.
