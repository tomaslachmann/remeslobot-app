---
status: accepted, upřesněno ADR 0042; změna telefonu navržená, přijme ji spike #18
---

# Hlas ve třech částech: telefon na hotové platformě, krystalizace přes gateway, rozum v Laravelu

Hlas má dvě úplně různé podoby. **Telefon** (parťák bere nepřijaté hovory zákazníků) jde přes hotovou hlasovou platformu: přepis, syntéza a řízení hovoru v reálném čase nestavíme. České číslo pro hlas i SMS je u Telnyxu (Twilio obojí na jednom českém čísle neumí). Navržená změna níže nahrazuje hotovou platformu vlastní službou `voice` nad Telnyxem; zatím neplatí, přijme ji spike #18. **Krystalizace** (řemeslník mluví a v rozhovoru živě vzniká blok) jde přes tenkou gateway v Node, protože Laravel na PHP-FPM dlouhá WebSocket spojení neudrží. Řeč se přepisuje jen na serveru, streamovaně přes gateway; rozpoznávání v telefonu se nepoužívá a Laravel vrací stav slotů na každé okno diktátu synchronně, bez SSE z PHP (ADR 0042).

Obě cesty jsou jen vstup a výstup. Agent, nástroje, pravidla, scénář a doménové akce jsou jen v Laravelu (ADR 0007, 0032 z části nahrazené ADR 0044, 0033). Gateway ani hlasová platforma nemají vlastní logiku ani přístup k databázi a volají Laravel stejně jako mobilní aplikace.

## Considered Options

- Vlastní hlasový stack (přepis, model, syntéza): levnější na minutu, ale latence a čeština v hluku neověřené; až po pilotu podle nákladů.
- Celý backend v Node kvůli WebSocketům: zamítnuto v ADR 0010 (návrh), pro jednoho vývojáře je soudržný framework levnější.
- Laravel Reverb nebo Octane pro streamování: zamítnuto, perzistentní stav workerů u multi-tenant aplikace je zbytečné riziko.

## Consequences

- Vznikne druhý nasazovaný proces (gateway v Node) a druhá hlasová integrace; obě musí mít stejnou autentizaci jako aplikace.
- Spiky fáze 0 rozhodují o detailech: provider přepisu češtiny, Telnyx hlas a SMS na jednom čísle, přesměrování u tří operátorů.

## Navržená změna telefonu (zatím neplatí, přijme ji spike #18)

Telefon nepůjde přes hotovou hlasovou platformu, ale přes **tenkou vlastní hlasovou vrstvu**: služba `voice` v Node z image gateway nad Telnyx Call Control a Media Streaming. Přepis (Deepgram EU, záloha Soniox EU, stejné rozhraní streamovaného přepisu jako diktát) a syntéza (Azure cs-CZ) jsou vyměnitelné adaptéry. Konec promluvy určuje endpointing přepisu. Je to obrat proti větě „přepis, syntéza a řízení hovoru v reálném čase nestavíme“ a důvody jsou:

- pro češtinu žádná platforma nemá model konce promluvy, takže by nám dala jen totéž, co endpointing přepisu;
- EU zpracování bez Enterprise smluv a bez dalšího zpracovatele (média jdou Telnyx → náš EU server → Deepgram EU, Azure EU);
- provoz podle ADR 0035: jen HTTPS přes stávající proxy, žádný Redis ani UDP porty;
- přepis je sdílený s diktátem: jeden kód, jedny metriky;
- náš kontrakt je malý: `voice` volá náš tah vlastním HTTP kontraktem a dostane celé `reply_customer` po kontrole (ADR 0036, 0041), žádný stream tokenů. `voice` je jen ucho a ústa, nástroje provádí náš tah.

V pilotu **bez skákání do řeči (barge-in)**: Bára odpověď vždy dořekne, co volající řekne mezitím, je další promluva zpracovaná po dohrání. Barge-in přijde v další fázi. Spike #18 měří latenci, endpointing v češtině, přepojení a cenu; výstupní kritéria a pořadí záloh jsou v `docs/fable/system-nad-agentem-telefon.md`, oddíly 4 a 5. Když kritéria nevyjdou, platí zálohy níže.

### Considered Options (navržená změna)

- Self-host LiveKit s agents-js nad týmž Telnyxem a týmž kontraktem (záloha 1): turn detector češtinu neumí, SIP služba potřebuje Redis a veřejné UDP porty proti ADR 0035.
- LiveKit Cloud (záloha 2, až s barge-inem): chytré přerušování běží jen jako cloudová inference a bez pinningu regionu jdou média mimo EU.
- Hotová platforma s modelem, která volá naše nástroje (Telnyx AI Assistants s vlastním LLM): nouzová záloha podle ADR 0036, každé volání nástroje pod stejnou bránou nástrojů jako náš tah.
