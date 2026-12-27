---
status: accepted, upřesněno ADR 0042; telefon přijatý po spiku #18 (13. a 14. 11. 2026)
---

# Hlas ve třech částech: telefon přes službu `voice`, krystalizace přes gateway, nástroje a data v Laravelu

Hlas má dvě úplně různé podoby. **Telefon** (parťák bere nepřijaté hovory zákazníků) jde přes vlastní službu `voice` v Node nad Vonage, viz oddíl „Telefon“. **Krystalizace** (řemeslník mluví a v rozhovoru živě vzniká blok) jde přes tenkou gateway v Node, protože Laravel na PHP-FPM dlouhá WebSocket spojení neudrží. Řeč se přepisuje jen na serveru, streamovaně přes gateway; rozpoznávání v telefonu se nepoužívá a Laravel vrací stav slotů na každé okno diktátu synchronně, bez SSE z PHP (ADR 0042).

Krystalizace je jen vstup a výstup: agent, nástroje, pravidla, scénář a doménové akce jsou v Laravelu (ADR 0007, 0032 z části nahrazené ADR 0044, 0033) a gateway nemá vlastní logiku ani přístup k databázi a volá Laravel stejně jako mobilní aplikace. **V telefonu je to jinak:** mozek hovoru je v `voice`. Nástroje, brána nástrojů, prompt, scénář, data a doménové akce zůstávají v Laravelu a `voice` s ním mluví jen vlastním HTTP kontraktem (ADR 0036).

## Telefon (přijato 13. a 14. 11. 2026)

Rozhodnutí zakladatele doslova:

- 13. 11. 2026 (#1006): „Realtime bude tady mozek, protože tah by přidal moc latence, jen bude napojené PoC na naše nástroje a workflow. Potřebujeme zachovat stream na realtimu, mezitím tvořím testování oddělené workflow kontroly, přímo při streamu se 2 možnostmi. 1 - oprava vygenerované věci a přehrávaní zpětně. 2 - realtime kontrola se zastavením a přehráním opravné věty něco ve stylu. "pardon, udělala jsem chybu. Má to být: "“
- 14. 11. 2026: „protože realtime musi byt mnozek a ne ucho“; „i kontroly vet musi delat realtime, podivej se jak jsem to rozpracoval to s2s“.
- K rozsahu (12. 11. 2026): „ne, tohle je porad moc práce na 3 tickety“ a volba „Ano, cesta platí, víc ticketů“. Z té cesty dál platí Vonage, služba `voice` a Gemini 3.8 Flash Lite TTS přes Google Cloud Agent Platform. Neplatí „ucho OpenAI Realtime → náš tah“.
- Ke skákání do řeči v pilotu: „Zapnout jako v PoC“.

Přijatá cesta:

- **Telefonie:** Vonage Voice API (NCCO `connect` na WebSocket, L16 16 kHz) → služba `voice` v Node z image gateway.
- **Mozek** je relace OpenAI Realtime s textovým výstupem: VAD, porozumění řeči, odpověď a volání nástrojů.
- **Kontrola vět:** každou větu kontroluje nezávislý soudce ve `voice` ve dvou režimech: blokujícím a optimistickém s opravnou větou.
- **Ústa** jsou Gemini 3.8 Flash Lite TTS přes Agent Platform (hlas Kore, `cs-CZ`, styl).
- Telefonie, mozek, soudce, režim kontroly i ústa jsou moduly za rozhraním v registru.
- **Skákání do řeči (barge-in) je v pilotu**, jako v PoC.
- Číslo podle #17 je na Vonage.

Důvody: latence („tah by přidal moc latence“), přirozenost a porozumění ze spiku a cena (AI asi 0,032 $/min, Vonage 0,0112 $/min). Měření spiku #18 a PoC #1006 jsou v `docs/research/09-hlas-telefon-spike.md`.

## Considered Options

- Vlastní hlasový stack (přepis, model, syntéza): levnější na minutu, ale latence a čeština v hluku neověřené; až po pilotu podle nákladů. Po spiku #18 překonáno: přijatá cesta je vlastní služba `voice` (oddíl „Telefon“).
- Celý backend v Node kvůli WebSocketům: zamítnuto v ADR 0010 (návrh), pro jednoho vývojáře je soudržný framework levnější.
- Laravel Reverb nebo Octane pro streamování: zamítnuto, perzistentní stav workerů u multi-tenant aplikace je zbytečné riziko.

Telefon:

- Telnyx: zamítnut, nemá SMS na českém čísle.
- Deepgram, Azure a MAI jako přepis: nepoužijí se, řeči rozumí mozek Realtime.
- Azure Vlasta jako hlas: nepoužije se, hlasem je Gemini.
- Realtime jako ucho a náš tah parťáka jako mozek: zamítnuto 13. 11. 2026 kvůli latenci.

Zálohy z dřívější navržené změny telefonu zůstávají (zakladatel 27. 12. 2026: „Ano, nechat jako zálohu“) pro případ, že měření prahu 2 s (#2498) dopadne špatně; nic z nich se teď nestaví. Níže je původní znění z doby, kdy telefonii měl dělat Telnyx (dnes Vonage):

- Self-host LiveKit s agents-js nad týmž Telnyxem a týmž kontraktem (záloha 1): turn detector češtinu neumí, SIP služba potřebuje Redis a veřejné UDP porty proti ADR 0035.
- LiveKit Cloud (záloha 2, až s barge-inem): chytré přerušování běží jen jako cloudová inference a bez pinningu regionu jdou média mimo EU.
- Hotová platforma s modelem, která volá naše nástroje (Telnyx AI Assistants s vlastním LLM): nouzová záloha podle ADR 0036, každé volání nástroje pod stejnou bránou nástrojů jako náš tah.

## Consequences

- Vznikne druhý nasazovaný proces (gateway v Node) a druhá hlasová integrace; obě musí mít stejnou autentizaci jako aplikace.
- Telefon přidává zpracovatele osobních údajů OpenAI a Google. Region (`eu`, nebo `global`) zůstává otevřený.
- Spiky fáze 0 rozhodují o detailech: provider přepisu češtiny, hlas a SMS na jednom čísle (rozhodnuto: Vonage, #17), přesměrování u tří operátorů.
