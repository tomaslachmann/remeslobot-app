---
status: accepted
---

# Vrácená změna: schválená zpráva, která kvůli změně neodešla

Rozhodl zakladatel 25. 12. 2026 (PR #2447, tickety #47, #2448, #2449, #2450).

## Kontext

Zpráva zákazníkovi, kterou řemeslník schválil, může čekat na odeslání (tiché hodiny, „Ráno v …“, okno na vrácení). Když se mezitím změní věc, o které mluví, přeověření před odesláním ji stáhne: stará cena, starý zbytek faktury ani čas, o kterém se znovu jedná, zákazníkovi neodejdou (ADR 0041; `Recheck` s `askOnRetry() === false`). Změna se ale může vrátit: řemeslník úpravu nabídky zahodí, platbu zapsanou omylem stornuje, navržený přesun termínu padne. Věc pak zase platí tak, jak ji zpráva říkala, zpráva je ale stažená a zákazník ji nemá.

První zadání to řešilo jen pro nabídku. Zakladatel k němu doslova: „uplne nesouhlasim - melo by to byt na vse i fakturu, ne? Tzn verzovane veci“.

## Rozhodnutí

Jedno pravidlo pro všechno, co se po schválení zprávy může změnit (zakladatel doslova: „Ano, jedno pravidlo v jádru zpráv (Doporučeno)“):

> Když se schválená zpráva zákazníkovi zastavila, protože se věc mezitím změnila, a ta změna se pak vrátila (zahozená úprava, storno platby, padlý přesun), Bára se Vás jednou zeptá, jestli zprávu poslat; sama nepošle.

K jednotlivým věcem (doslova):

- Nabídka: „Nabídnout poslat původní (Doporučeno)“.
- Faktura (odpověď se zbytkem po noční platbě; připomínka stažená omylem zapsanou platbou a storno): „Stejně jako u nabídky (Doporučeno)“. Stará částka neodejde a Bára to řekne; po stornu se zeptá, jestli připomínku poslat.
- Dokument (záruční list schválený na dva roky, v noci změněný na tři): „Neposlat a říct Vám to (Doporučeno)“. Stará verze neodejde a Bára nabídne poslat novou. Dokud starší verzi dokumentu nejde vrátit, není u něj co vracet; modul s otázkou přibude, až to půjde.
- Termín (potvrzení čtvrtka stažené návrhem na pátek, pátek padl): „Potvrdit čtvrtek rovnou (Doporučeno)“.

**Výjimka termínu.** Po padlém přesunu se původní čas potvrdí rovnou, bez otázky. Důvodem není jiný modul: termíny potvrzuje Bára sama podle dohody o termínech, původní čas už řemeslník schválil a cena se nemění. Když dohoda potvrzení nepovoluje, Bára se zeptá jako u ostatních věcí.

## Co pravidlo znamená

- **Schválená zpráva.** Zpráva, kterou řemeslník schválil na kartě nebo která je následkem jeho karty („Posílám nabídku“). Zpráva, kterou Bára zahájila sama z myšlení a řemeslník ji neviděl (připomenutí nabídky), sem nepatří; výjimkou je potvrzení termínu podle dohody.
- **Zastavila se, protože se věc změnila.** Stáhlo ji přeověření obsahu, které se u opakování neptá „Poslat i tak?“. Zpráva stažená z jiného důvodu (zákazník mezitím napsal, lhůta, strop) má vlastní pravidla.
- **Změna se vrátila.** Přeověření, které zprávu stáhlo, by ji dnes pustilo. Cena, která se vrátí jinak (nová verze nabídky se stejnou cenou), je nová zpráva, ne vrácená změna.
- **Zákazník ji nemá.** Ne u zprávy, o které se neví, jestli došla; ne u odpovědi na dotaz, na který mu mezitím odpověděl někdo jinak; ne u zákazníka, který řekl „nepište mi“.
- **Jednou.** Dokud otázka čeká, nebo když na ni řemeslník řekl ne, druhá na tutéž zprávu nevznikne, ani po dalším vrácení. Když řekl ano a zprávu zastavila další změna, po jejím vrácení se Bára zeptá znovu.
- **Sama nepošle.** Otázka je karta „poslat tu samou zprávu“ bez podpisu (zprávu už jednou schválil). Po „ano“ odejde tatáž zpráva a před odesláním se přeověří znovu. Když mezitím přestala platit, nový pokus nevznikne a karta řekne proč.

## Kde se pravidlo vynucuje

Jedno místo v jádru odchozích zpráv (`Rooms\Outbound\Returned\ReturnedChanges`), konzument logu událostí. Věci jsou moduly `ReturnedMatter` v registru; jádro se podle druhu věci ani přeověření nevětví. Modul říká jen to, co se u věci liší:

| Metoda | Co říká |
|---|---|
| `returnedBy()` | která událost změnu vrací a které věci |
| `messages()` | které schválené zprávy k věci patří a která má přednost |
| `answers()` | jestli zpráva odpovídá na dotaz zákazníka |
| `settle()` | zeptat se větou o věci, nebo poslat rovnou podle dohody |
| `note()` | co o tom Bára ví ve větě o vrácené změně |

Pravidlo se spouští nad událostí, ne v příkazu karty: platí, ať změnu vrátil kdokoli a kudykoli (karta, hlas, zákazník, lhůta). Kartu, jejímž vyřízením se změna vrátila, jádro dohledá z události a otázka na ni naváže. Zprávu před rozhodnutím zamkne, takže dvě vrácení naráz otázku nezdvojí.

Test registru (`tests/Arch/ReturnedMattersTest.php`) shodí přeověření bez otázky, ke kterému nikdo neřekl, která věc v registru jeho zprávy řeší, nebo proč žádná. Nový druh věci tak pravidlo nemůže tiše obejít. Obecné přeověření tvrzení v odpovědi má výjimku: odpověď s tvrzením o věci vybírá modul věci.

## Důsledky

- Nová věc, o které zprávy mluví, je nový modul a registrace; do jádra nesahá.
- Dokud modul věci chybí, zpráva po vrácené změně zůstane stažená a Bára se nezeptá. Chybějící věci jsou vyjmenované ve výjimkách testu registru.
- Dokud otázka o zprávě k faktuře čeká, další připomínka téže faktury nevznikne (#2479; zakladatel 26. 12. 2026: „Ano, počkat (Doporučeno)“). Myšlení počká a pokyn řemeslníka „připomeň“ v rozhovoru skončí u téže otázky; jiných faktur zákazníka se to netýká. „Nezaplatil, připomeň“ na otázku k platbě je i odpověď na ni: zastavená připomínka, která zase platí, odejde hned a otázka se stáhne. Karta s připomínkou, která vznikla dřív, než jiná k téže faktuře odešla, už neplatí: po schválení nic nepošle a řekne, že mezitím odešla jiná, a jakmile ta jiná odejde, Bára kartu stáhne. Otázka, po jejímž „ano“ by už nic neodešlo (přišla další platba), připomínku nedrží. Které zprávy k faktuře patří, říká modul věci; hledání čekající otázky je společné (`ReturnedMessageQuestion::waitingAmong()`).
- Totéž platí pro nabídku (#2522; zakladatel 27. 12. 2026: „Ano, samostatný tiket (Recommended)“): dokud otázka o zprávě k nabídce čeká, Bára tutéž nabídku sama nepřipomene. Připomenutí na pokyn řemeslníka jde vlastními slovy (`write_customer`) a otázka ho nedrží. Karta s připomenutím, která vznikla dřív, než původní nabídka po „ano“ odešla, už neplatí: po schválení nic nepošle a řekne, že tahle nabídka zákazníkovi mezitím odešla nebo čeká na odeslání, a po odeslání ji Bára stáhne. Myšlení se ptá nabídky šablony (`AskedOffer`), druh dokladu jádro nezná.
- Otázka vzniká až po zpracování události, tedy chvíli po vrácení změny. Věta Báry o vrácené změně ji zmíní, jen když už čeká.
