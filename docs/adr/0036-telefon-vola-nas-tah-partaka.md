---
status: accepted, upřesněno ADR 0041
---

# V telefonu přemýšlí náš tah parťáka, hlasová platforma je jen ucho a ústa

Hotová hlasová platforma (ADR 0034) má vlastní model a umí volat naše nástroje. Nepoužijeme to: platforma volá náš **tah parťáka** jako vlastní model. Dostane přepis a vrátí text k vyslovení a commandy. Scénář, oznámení AI, kontrola nástrojů proti scénáři a obrana proti prompt injection tak běží na jednom švu pro výlohu, e-mail i telefon a mají jedny testy. Dva mozky by se dřív nebo později rozešly v tom, co smí zákazníkovi slíbit.

## Upřesnění (ADR 0041)

Pro jakoukoli hlasovou vrstvu platí:

- Tah dostane dokončenou promluvu a vrátí **celé `reply_customer`** po kontrole tvrzení, ne stream. Telefonní varianta má pole `control` (`transfer_to_tradesman`, `take_message`, `hang_up`), které hlasová vrstva provede po dohrání odpovědi. Věty s cenou nebo časem renderuje kód v mluvené podobě.
- `control` od modelu platí jen s odpovědí, která kontrolou prošla. Šablona předání zazní a kód nastaví `control = take_message` ve třech případech: odpověď neprojde kontrolou ani napodruhé, místnost je v režimu „mluvím jen já“, nebo je dosažen denní strop tahů na zákazníka (invariant odchozí zprávy, ADR 0041). Při samostatnosti `ask` zazní šablona předání bez `take_message`: `reply_customer` jde řemeslníkovi jako návrh a hovor pokračuje.
- Schválenou odpověď z hovoru (při `ask` nebo „mluvím jen já“) pošle exekutor návrhů **SMS** na číslo volajícího s `initiated_by = reply`: tiché hodiny ji nedrží a má okno na vrácení (ADR 0038).
- Úvodní věta s oznámením AI je z kódu a je první zprávou kanálu `phone` v místnosti volajícího.
- Nejvýš jeden tah v letu na hovor.
- Vzkaz zapisuje Laravel přes `Actions::run` s klíčem `call:{call_id}:message` (nejvýš jeden na hovor): číslo, čas a shrnutí z karantény nad přepisem hovoru (jen pro obsah vzkazu, není to brána tahu), nikdy volný text modelu. Po denním stropu tahů obsahuje vzkaz jen číslo a čas (`skip_extraction`) a model se nevolá. Otázka řemeslníkovi z předání v hovoru má klíč `call:{call_id}:handoff`.

Se službou `voice` (navržená změna ADR 0034, přijme ji #18) platí navíc:

- Kontrakt je **vlastní HTTP** v interní síti (`/internal/phone/calls`, `/turns`, `/end`, podepsané HMAC), ne streamovaný endpoint platformy ve tvaru OpenAI. Normativní tvar (endpointy, idempotence, chybové odpovědi) je v návrhu `docs/fable/system-nad-agentem.md`, §2.2 „Kontrakt `voice` ↔ Laravel“, dokud ho #120 nepřevede do schémat v `packages/contracts`.
- Než tah odpoví, `voice` přehraje přemosťovací frázi z cache; fráze a záložní věty dostane z kódu.
- Když volající pokračuje dřív, než odpověď zazní, `voice` odpověď zahodí a pošle spojenou promluvu; zpráva zahozeného tahu zůstane v historii jako nevyslovená a její akce jsou idempotentní.
- Když Laravel nebo model neodpoví, `voice` přehraje předsyntetizovanou větu a přepojí hovor na mobil řemeslníka bez Laravelu; záznam hovoru doručí později a Laravel z něj zapíše vzkaz jen s číslem, časem a důvodem.
- Kontrakt v pilotu nemá kanál z Laravelu do běžícího hovoru. V pilotu přepojuje jen parťák přes `control = transfer_to_tradesman`; převzetí hovoru řemeslníkem (živý přepis v aplikaci, „Převzít“) kontrakt rozšíří v další fázi spolu s barge-inem.

## Considered Options

- Model a prompt v hlasové platformě, která volá naše nástroje přes webhook: nižší latence a méně práce, ale scénář by se psal dvakrát a testy švu 3 by telefon nepokryly. Zůstává jako záloha, když spike latence nevyjde; každé volání nástroje pak jde pod stejnou bránou nástrojů jako z našeho tahu (ADR 0041).

## Consequences

- Tah parťáka vrací celou odpověď po kontrole, ne stream. Cíl je medián 1,5 s od konce promluvy do první věty odpovědi a přemosťovací fráze do 0,5 s; ověří spike #18.
- Hlasová platforma nemá přístup k datům ani logiku; je to adaptér jako výloha nebo SMS.
