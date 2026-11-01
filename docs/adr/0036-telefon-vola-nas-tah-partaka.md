---
status: accepted
---

# V telefonu přemýšlí náš tah parťáka, hlasová platforma je jen ucho a ústa

Hotová hlasová platforma (ADR 0034) má vlastní model a umí volat naše nástroje. Nepoužijeme to: platforma volá náš **tah parťáka** jako vlastní model. Dostane přepis a vrátí text k vyslovení a commandy. Scénář, oznámení AI, kontrola nástrojů proti scénáři a obrana proti prompt injection tak běží na jednom švu pro výlohu, e-mail i telefon a mají jedny testy. Dva mozky by se dřív nebo později rozešly v tom, co smí zákazníkovi slíbit.

## Considered Options

- Model a prompt v hlasové platformě, která volá naše nástroje přes webhook: nižší latence a méně práce, ale scénář by se psal dvakrát a testy švu 3 by telefon nepokryly. Zůstává jako záloha, když spike latence nevyjde.

## Consequences

- Tah parťáka musí odpovídat streamovaně a první slova vrátit do zhruba sekundy; ověří spike fáze 0.
- Hlasová platforma nemá přístup k datům ani logiku; je to adaptér jako výloha nebo SMS.
