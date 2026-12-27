---
status: accepted, upřesněno ADR 0041; mozek hovoru změněn 13. 11. 2026
---

# V telefonu přemýšlí Realtime ve `voice`, nástroje a data jsou naše

Hovor vede mozek ve službě `voice`: relace OpenAI Realtime (ADR 0034). Rozumí řeči, odpovídá a volá nástroje. Na data ale mozek sám nesahá: nástroje provádí Laravel pod **branou nástrojů** (ADR 0041) se skutečnými daty; každé volání nástroje jde pod stejnou bránou jako z našeho tahu. Je to cesta, která byla v původním znění zálohou (model v hlasové vrstvě volá naše nástroje pod stejnou bránou).

Zakladatel 13. 11. 2026 (#1006): „Realtime bude tady mozek, protože tah by přidal moc latence, jen bude napojené PoC na naše nástroje a workflow.“ 14. 11. 2026: „protože realtime musi byt mnozek a ne ucho“.

## Jak hovor běží

- Laravel dodá na začátku hovoru prompt, scénář a definice nástrojů režimu `phone` v kanonickém formátu nezávislém na providerovi.
- Nástroje z hovoru provádí Laravel pod branou nástrojů se skutečnými daty. Strop je 5 volání nástrojů na jednu promluvu volajícího (zakladatel 27. 12. 2026: „Na promluvu“).
- Hovor se průběžně zapisuje do místnosti volajícího, a to jen to, co zaznělo.
- Hovor je jeden tah `phone` bez volání modelu v Laravelu a nedrží místnost. Po denním stropu jde hovor bez mozku. Při samostatnosti `ask` a v režimu „mluvím jen já“ jde hovor jen se zápisem (zakladatel 14. 11. 2026: „Hovor jen se zápisem (Recommended)“): Bára se představí, vyslechne, zapíše vzkaz nebo poptávku a nic neslíbí; řemeslník odpoví později SMS.
- Řízení hovoru (zavěsit, přepojit, vzkaz) jsou nástroje relace a provedou se po dohrání zkontrolované odpovědi.
- Úvodní věta s oznámením AI je z kódu (zakladatel 14. 11. 2026: „Kód (Recommended)“), předsyntetizovaná, a Realtime pokračuje po ní. Z kódu jsou i přemosťovací fráze a záložní věty.
- **Zvuk hovoru se neukládá**, ukládá se jen přepis (zakladatel 12. 11. 2026: „Neukládat zvuk (Recommended)“). Ani Vonage hovor nenahrává a úvodní věta ohlašuje jen AI. Výjimkou je dev režim kvůli evalům a ladění (zakladatel: „ale budeme ukládat hovory teď v dev módu, ok ? skrz evaly a lzeni“): nahrává se jen tam, úvodní věta to ohlásí a záznam zůstává mimo git.

## Kontrola vět

Každou odpověď mozku kontroluje ve `voice` nezávislý soudce vět (ADR 0041), v blokujícím nebo optimistickém režimu.

- Výchozí režim v pilotu: „Rozhodne měření ve spiku (Recommended)“. Poskytovatel soudce: „Porovnat ve spiku (Recommended)“ (OpenAI proti jinému poskytovateli, například Gemini Flash, Haiku).
- V blokujícím režimu po zamítnutí přijde **nová odpověď bez omluvy** (Realtime dostane důvod a odpoví znovu).
- Když zamítnutá věta mohla zaznít, následuje opravná věta. Nejvýš jedna oprava na obrat.
- Když neprojde ani opravná odpověď: šablona předání a vzkaz.

## Skákání do řeči

V pilotu je zapnuté („Zapnout jako v PoC“). Přerušená odpověď se do historie zapíše jen v té části, která zazněla.

## Kontrakt `voice` ↔ Laravel

Vlastní HTTP v interní síti, podepsané HMAC: `/calls`, `/calls/{call_id}/utterances`, `/calls/{call_id}/sentences`, `/calls/{call_id}/tools/{name}` s výsledkem `{ text, is_error, decision }` a `/calls/{call_id}/end` (tvar podle PoC #1006, `routes/api.php` a `PhonePocController.php` ve větvi `spike/18-turns`). Normativní tvar (pole, idempotence, chybové odpovědi) je ve schématech v `packages/contracts` (#1008). Přehled je v návrhu `docs/fable/system-nad-agentem.md`, §2.2.

## Zálohy a co zůstává

- Zálohy při výpadku Realtime, soudce, Laravelu a hlasu: hovor nesmí padnout. Každá záloha přepojí na řemeslníka bez Laravelu, nebo řekne „ozveme se“ a zavěsí (#254).
- Když Laravel nebo model neodpoví, `voice` přehraje předsyntetizovanou větu a přepojí hovor na mobil řemeslníka bez Laravelu; záznam hovoru doručí později a Laravel z něj zapíše vzkaz jen s číslem, časem a důvodem.
- Vzkaz zapisuje Laravel přes `Actions::run` s klíčem `call:{call_id}:message` (nejvýš jeden na hovor): číslo, čas a shrnutí z karantény nad přepisem hovoru (jen pro obsah vzkazu, není to brána tahu), nikdy volný text modelu. Po denním stropu tahů obsahuje vzkaz jen číslo a čas a model se nevolá. Otázka řemeslníkovi z předání v hovoru má klíč `call:{call_id}:handoff`.
- Schválenou odpověď z hovoru pošle exekutor návrhů **SMS** na číslo volajícího s `initiated_by = reply`: tiché hodiny ji nedrží a má okno na vrácení (ADR 0038). Když řemeslník po hovoru něco změní nebo odpoví (jiný termín, odpověď na dotaz z hovoru, cena), i po hovoru jen se zápisem, zpráva dojde volajícímu (#1032). Při `ask` a „mluvím jen já“ jde hovor jen se zápisem, v hovoru návrh `reply_customer` nevzniká a řemeslník odpoví později SMS.
- Úvodní věta je první zprávou kanálu `phone` v místnosti volajícího.
- Převzetí hovoru řemeslníkem (živý přepis v aplikaci, „Převzít“) zůstává v další fázi.

## Další rozhodnutí zakladatele ze spiku (#1005), doslova

- Cena: „Ano, jen od řemeslníka“.
- Číslo volajícího: „dál ještě asi ukládat rovnou číslo ze kterého se volá, ne ?“
- Poptávky: „a při těchto dotazech nemluvit o zakázkách, ale poptávkách ještě.“

## Nahrazeno 13. 11. 2026

Původní rozhodnutí: v telefonu přemýšlel náš tah parťáka a hlasová platforma jen převáděla řeč. Tah dostal dokončenou promluvu a vrátil celé `reply_customer` po kontrole tvrzení, s polem `control`, nejvýš jeden tah v letu na hovor, kontrakt `/turns`. Pro telefon nic z toho neplatí a `/turns` se nepoužívá. Důvodem byla latence.

## Consequences

- Mozek hovoru je mimo Laravel a mimo port `App\Domain\Ai` (úzká výjimka v ADR 0041). Nová pravidla pro zápis a akce se dělají v bráně nástrojů v Laravelu.
- Cíl latence z 2. 11. 2026 (medián 1,5 s od konce promluvy do první věty odpovědi, přemosťovací fráze do 0,5 s) PoC nesplnilo (`docs/research/09-hlas-telefon-spike.md`).
- Práh pro zálohy je 2 s (zakladatel 27. 12. 2026: „Práh platí, změřit znovu“): po zkrácení odpovědí a nastavení modelu se zpoždění změří znovu (#2498) a podle výsledku se rozhodne o zálohách (ADR 0034).
- `voice` do databáze nesahá; s Laravelem mluví jen kontraktem.
