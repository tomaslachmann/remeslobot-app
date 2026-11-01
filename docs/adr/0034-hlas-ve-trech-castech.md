---
status: accepted
---

# Hlas ve třech částech: telefon na hotové platformě, krystalizace přes Node bránu, rozum v Laravelu

Hlas má dvě úplně různé podoby. **Telefon** (parťák bere nepřijaté hovory zákazníků) jde přes hotovou hlasovou platformu: přepis, syntéza a řízení hovoru v reálném čase nestavíme. České číslo pro hlas i SMS je u Telnyxu (Twilio obojí na jednom českém čísle neumí). **Krystalizace** (řemeslník mluví a v rozhovoru živě vzniká blok) jde přes tenkou Node bránu, protože Laravel na PHP-FPM dlouhá WebSocket spojení neudrží. Rozpoznávání řeči je hybridní: v telefonu, pokud ho zařízení česky umí, jinak streamovaný přepis přes bránu.

Obě cesty jsou jen vstup a výstup. Agent, nástroje, pravidla, scénář a doménové akce jsou jen v Laravelu (ADR 0007, 0032, 0033). Brána ani hlasová platforma nemají vlastní logiku ani přístup k databázi a volají Laravel stejně jako mobilní aplikace.

## Considered Options

- Vlastní hlasový stack (přepis, model, syntéza): levnější na minutu, ale latence a čeština v hluku neověřené; až po pilotu podle nákladů.
- Celý backend v Node kvůli WebSocketům: zamítnuto v ADR 0010 (návrh), pro jednoho vývojáře je soudržný framework levnější.
- Laravel Reverb nebo Octane pro streamování: zamítnuto, perzistentní stav workerů u multi-tenant aplikace je zbytečné riziko.

## Consequences

- Vznikne druhý nasazovaný proces (Node brána) a druhá hlasová integrace; obě musí mít stejnou autentizaci jako aplikace.
- Spiky fáze 0 rozhodují o detailech: on-device čeština, Telnyx hlas a SMS na jednom čísle, přesměrování u tří operátorů.
