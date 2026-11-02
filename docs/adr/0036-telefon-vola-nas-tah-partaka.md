---
status: accepted
---

# V telefonu přemýšlí náš tah parťáka, hlasová platforma je jen ucho a ústa

Hotová hlasová platforma (ADR 0034) má vlastní model a umí volat naše nástroje. Nepoužijeme to: platforma volá náš **tah parťáka** jako vlastní model. Dostane přepis a vrátí text k vyslovení a commandy. Scénář, oznámení AI, kontrola nástrojů proti scénáři a obrana proti prompt injection tak běží na jednom švu pro výlohu, e-mail i telefon a mají jedny testy. Dva mozky by se dřív nebo později rozešly v tom, co smí zákazníkovi slíbit.

## Upřesnění (ADR 0041)

Platí pro jakoukoli hlasovou vrstvu, s navrženou změnou ADR 0034 pro službu `voice`. Normativní tvar kontraktu (endpointy, HMAC, idempotence, chybové odpovědi) je v návrhu `docs/fable/system-nad-agentem.md`, §2.2 „Kontrakt `voice` ↔ Laravel“; schémata leží v `packages/contracts`.

- Kontrakt je **vlastní HTTP** v interní síti (`/internal/phone/calls`, `/turns`, `/end`), ne streamovaný endpoint platformy ve tvaru OpenAI.
- Úvodní věta s oznámením AI, přemosťovací fráze a záložní věty jsou z kódu; úvodní věta je první zpráva kanálu `phone` v místnosti volajícího.
- Tah dostane dokončenou promluvu a vrátí **celé `reply_customer`** po kontrole tvrzení, v telefonní variantě s polem `control` (`transfer_to_tradesman`, `take_message`, `hang_up`). Věty s cenou nebo časem renderuje kód v mluvené podobě. Než tah odpoví, hlasová vrstva přehraje přemosťovací frázi z cache.
- Nejvýš jeden tah v letu na hovor. Když volající pokračuje dřív, než odpověď zazní, hlasová vrstva odpověď zahodí a pošle spojenou promluvu; zpráva zahozeného tahu zůstane v historii jako „nevysloveno“ a její akce jsou idempotentní.
- Když Laravel nebo model neodpoví, hlasová vrstva přehraje předsyntetizovanou větu a přepojí hovor na mobil řemeslníka bez Laravelu; záznam hovoru doručí později a Laravel z něj zapíše vzkaz jen s číslem, časem a důvodem.

## Considered Options

- Model a prompt v hlasové platformě, která volá naše nástroje přes webhook: nižší latence a méně práce, ale scénář by se psal dvakrát a testy švu 3 by telefon nepokryly. Zůstává jako záloha, když spike latence nevyjde; každé volání nástroje pak jde pod stejnou bránou jako z našeho tahu (ADR 0041).

## Consequences

- Tah parťáka vrací celou odpověď po kontrole, ne stream. Cíl je medián 1,5 s od konce promluvy do první věty odpovědi a přemosťovací fráze do 0,5 s; ověří spike #18.
- Hlasová platforma nemá přístup k datům ani logiku; je to adaptér jako výloha nebo SMS.
