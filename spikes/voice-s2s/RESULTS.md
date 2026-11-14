# Spike #18 s2s – průběžné výsledky

Lokální měření bez telefonu: testovací klient místo Vonage (`tools/ws-client.ts`), věty volajícího z `say -v Zuzana`,
stejné scénáře pro všechny (`short` 7 vět s jedním skočením do řeči, `job` úprava zakázky s profilem, `r` hodně ř,
`long` 13 vět). „Konec řeči“ = skutečný konec věty volajícího v klientovi (ne VAD). Ceny z usage v lokálním logu
provozu OpenAI (`data/openai-*.jsonl`) a z tokenů Anthropic; Azure TTS odhadem $15 za 1 mil. znaků.
Malé vzorky (1–4 hovory na řádek): čísla jsou orientační.

Stav k 12. 11. 2026, 13:50. gpt-transcribe je vyřazený (rozhodnutí 12. 11.): řádky W1 s ním zůstávají jen jako data. Doplňuje se po každé položce.

## Tabulka workflow

| Workflow | První zvuk (medián / p90) | První obsah | Ticho při skočení do řeči | Porozumění (jméno / adresa / telefon v nástrojích) | Nástroje a vymýšlení (`job`) | Ř | $/min |
|---|---|---|---|---|---|---|---|
| (vyřazeno) W1 pipeline gpt-transcribe → Haiku → Vlasta | 2,5–2,6 s / 3,1 s | = první zvuk | ~0,2 s (server VAD přepisu) | 2/2 ✓ (= přepis) | sáhl po `check_availability` místo `list_free_slots`, úterý „nemám“ (2/2); poznámka a dotaz na slevu ✓, nic nevymyslel | Vlasta ✓ (poslech) | ~0,008 |
| (vyřazeno) W1 pipeline gpt-transcribe → Sonnet low → Vlasta | 3,1–3,4 s / 4,3 s | = první zvuk | ~0,2 s | 2/2 ✓ | bez chyby: návštěva, okna, hold úterý 9:00 „čeká na potvrzení“, poznámka, dotaz ✓ | Vlasta ✓ | ~0,018 |
| (vyřazeno) W1 pipeline gpt-transcribe → Sonnet medium → Vlasta | 2,9–3,6 s / 4,2 s | = první zvuk | ~0,2 s | ✓ | `check_availability` místo `list_free_slots`; **přečetl nahlas vlastní úvahu** („Dnes nevím přesné datum…“) | Vlasta ✓ | ~0,015 |
| (vyřazeno) W1 pipeline gpt-transcribe → Luna (effort none) → Vlasta | 4,2–4,5 s / 6,1 s | = první zvuk | ~0,2 s | 1/1 ✓ | `job` bez chyby (hold, čeká na potvrzení); v `short` smyčka `record_inquiry` s „neznámé“ a 4 otázky za sebou, `end_call` bez rozloučení volajícího | Vlasta ✓ | ~0,007 |
| W1 pipeline MAI → Haiku → Vlasta | 1,97–2,29 s / 2,86 s | = první zvuk | 0,52–0,77 s (první interim MAI ~0,8 s po začátku řeči) | MAI: „Lacatoš“/„Lakatos“, telefon jednou chybí, „Třebízského“ špatně; Haiku bere, co slyší | `check_availability` místo `list_free_slots` (jako s gpt-transcribe); poznámka a `ask_tradesman` ✓ | Vlasta ✓ | ~0,013 + MAI ~0,009 |
| W1 pipeline MAI → Sonnet low → Vlasta | `short` 3,12 s / 3,49 s, `job` 2,56 s / 3,13 s | = první zvuk | 0,63 s | MAI: „Lakatos“, adresa ✓, telefon zkomolený („777 123 400 56“); Sonnet si všiml číslice navíc, nezapsal ho a zeptal se znovu | `job` bez chyby (zakázka, volna, hold úterý 9:00 s náhradou návštěvy, poznámka, dotaz); jednou řekl nahlas úvahu („Rozloučím se, ale číslo mám nejisté…“) | Vlasta ✓ | ~0,018 + MAI ~0,009 |
| W1 pipeline MAI → Luna (effort none) → Vlasta | `short` 3,64 s / 7,12 s | = první zvuk | 0,50 s | jméno „Lakatos“ a adresa ✓, zkomolený telefon zapsala, jak ho MAI slyšel | `short`: věty před a po nástroji se opakují („Kde se to nachází?“ 2×), 6× `record_inquiry`; **`job`: po pozdravu sama ukončila hovor (`end_call`)** | Vlasta ✓ | ~0,006 + MAI ~0,009 |
| W2 GPT-Live + Haiku (stream po větách) | 1,59 / 1,83 s (překlenutí) | 3,17 / 3,44 s (2 hovory) | – | – | Haiku občas pošle úvahu jako větu („Je potřeba zapsat poptávku…“) a GPT-Live ji řekne | hlas GPT-Live | ~0,050 |
| W2 GPT-Live + Haiku (bez streamu, staré) | 1,77 s (překlenutí) | 3,36 s / 4,32 s | 1,1–2,0 s | – | – | hlas GPT-Live | ~0,05 |
| W3 GPT-Live + Responses (Luna) | 1,74 s (překlenutí) | 4,41 s / ~5,0 s | – | 2/3 („Lakataš“, „Třebíského“) | `job`: návštěva, okna, poznámka, dotaz ✓; navíc anglický `record_inquiry` na začátku | hlas GPT-Live | ~0,051 |
| W4 Realtime 2.1 (barge=own) | 1,3–2,3 s (long: 2,34 s / 2,83 s) | = první zvuk | ~0,18 s | 7/8 jmen (jednou „František“), adresa a telefon 8/8 | `job` bez chyby: návštěva, okna, hold úterý 8–12 „čeká na potvrzení“, poznámka, dotaz; nic nevymyslel | zažídit, zaměžení (hlas OpenAI) | ~0,08 (long 0,080) |
| W5 Realtime 2.1 mini (barge=own) | 1,4–1,9 s | = první zvuk | ~0,17–0,19 s | 2/7 jmen („Josef Rádlo“, „Lukáš“, „Lakatofranc“…), adresa ✓ krom ř („třebíské“) | špatné nástroje (`record_inquiry`, `check_availability`), „Ahoj“, tyká, polské „zapsaliśmy“; poznámka a dotaz ✓ | zažídit (hlas OpenAI) | ~0,020–0,024 |
| W6 hybrid 2.1 text → Vlasta (věty) | 2,0–2,2 s / 2,5 s | = první zvuk | ~0,17–0,20 s | 5/6 („Franz“ jednou), adresa a telefon 6/6 | `job` bez chyby (hold úterý 9–10 „čeká na potvrzení“, poznámka, dotaz) | Vlasta ✓ | ~0,036–0,047 |
| W7 hybrid mini text → Vlasta (věty) | 1,7–1,9 s / 2,2–2,5 s | = první zvuk | ~0,18 s | 1/5 jmen („Jan“, „Lakatóš“, „Laktaš“), adresa ✓ krom ř („Třebíčská“) | `job` (1,86 s / 2,45 s): `check_availability` + nová `record_inquiry` místo přesunu zakázky, vymyslel „z posledního rozhovoru“, do pozdravu prosákl kus promptu („Rozsah: co konkrétně…“); poznámka a dotaz na slevu ✓ | Vlasta ✓ | ~0,013–0,014 (`job` 0,0127) |
| W4–W7 s barge=mai | beze změny | | ~0,17–0,20 s, stejně jako own (Realtime VAD zastaví dřív, než MAI pošle první interim) | | | | + MAI ~0,009 $/min (odhad $0,54/h) |
| W8 Realtime ucho a hlas + Haiku (stream po větách, fronta) | 3,03 s / 3,57 s (dřív ~4,5 s) | = první zvuk | ~0,2 s (Realtime VAD) | = přepis Realtime | otázky se opakují (mozek nevidí, co už zaznělo, jen přepis) | hlas OpenAI | ~0,064 |

## Zjištění po položkách

### Tempo Vlasty (`&rate=`, všechny cesty s Azure po větách: W1, W6, W7)
- REST syntéza posílá SSML s `<prosody rate="…">` (`src/speech/azure/rest-synth.ts`). Výchozí `+15%` podle výběru zakladatele („13–17 je sweetspot“), `&rate=` doladí: `rate=13`, `rate=17`, `rate=-10` (stačí číslo, `+` by se v URL změnilo na mezeru).
- Stejná věta trvá s `+0%` 4,79 s, s `+15%` 4,16 s. První bajt Azure se nemění (0,13–0,30 s).
- `&azure=stream` (SDK text stream) SSML nebere, tempo tam neplatí (v deníku hovoru `tts_rate_ignored`).
- Měření před 12. 11. 13:55 jsou s tempem +0 %.

### Skákání do řeči: barge=own proti barge=mai (scénář `barge`, 1 hovor na variantu W4–W7)
- Čas od začátku řeči volajícího do ticha Báry: `own` 0,09–0,27 s (medián ~0,19 s), `mai` 0,08–0,20 s; rozdíl je šum. Server VAD Realtime pošle `speech_started` 0,17–0,20 s po začátku řeči, první interim MAI přijde ~0,8 s po začátku (pipeline s MAI: 0,82 s). MAI proto Báru zastavil jen 2× za 4 hovory (když VAD nezareagoval, např. „mh“), jinak už nebylo co zastavit.
- Falešné spuštění: krátké „Mhm.“ do řeči zastavilo Báru ve všech 8 hovorech (own i mai). Ani jeden detektor ho neodfiltruje; práh „jakýkoli text“ u MAI je stejně citlivý jako VAD. Šum a ozvěnu Báry lokálně změřit nejde (klient nemá ozvěnu ani šum), to až z telefonu.
- Věta volajícího po skočení do řeči prošla celá ve všech případech (jméno, „koupelna“, telefon v přepisu nebo argumentech).
- „Nezastavila“ u skočení po 2,0 / 3,2 s znamená, že Bára už domluvila (krátká odpověď), ne chybu.
- Závěr: MAI jako detektor v s2s s Realtime nic nezrychlí. Smysl by měl jen s chytřejším prahem (ignorovat „mhm“ a krátké souhlasy), což by ale zase zpozdilo zastavení na ~0,8 s a víc.
- Nahrávky: `data/local-wav/local-brain-barge-1794479860461.wav` (2.1 own), `…-1794479931073.wav` (2.1 mai), `…-1794479711876.wav` (hybrid 2.1 own), `…-1794479786296.wav` (hybrid 2.1 mai).

### Hybrid Realtime text → Azure Vlasta (`?mode=brain&tts=azure`, W6/W7)
- Výslovnost ř řeší: čte rodilý hlas Azure, Realtime vrací jen text. Nahrávky ř: `data/local-wav/local-brain-r-1794476202262.wav` (2.1), `…-1794476303433.wav` (mini), stream `…-1794477312120.wav`.
- Latence: 2.1 hybrid 2,0–2,2 s proti čistému 2.1 1,5 s ve stejném běhu (+0,5–0,7 s). Rozpad: s textovým výstupem model nejdřív volá nástroj a mluví až po něm (+0,6 s); pokyn „před nástrojem napiš krátkou větu“ (`textOutputPreamble`) to stáhl z 2,24 na 2,01 s. Zbytek je čekání na konec první věty (~0,1–0,2 s) a první bajt Azure (0,2–0,4 s). Mini hybrid +0,3 s.
- Cena: 2.1 hybrid ~0,04 $/min proti 0,089 čistého (odpadá výstupní zvuk OpenAI, 47 % ceny); mini hybrid ~0,013 proti 0,024. Azure TTS ~0,005–0,007 $/min.
- Skákání do řeči funguje: zahodit frontu, zrušit syntézu Azure, `response.cancel`; Bára zmlkne za ~0,17–0,20 s.

### Azure text streaming (`&azure=stream`)
- JS Speech SDK 1.53.0 `SpeechSynthesisRequest` s `TextStream` (v2 WebSocket) funguje (preview), bere se z `node_modules` voice-latency ve worktree spike-18.
- Žádný zisk latence: delta → zvuk ~0,6–0,8 s jako po větách (Azure si text stejně bufferuje). 2.1 hybrid stream 2,12 s proti 2,01 s po větách (1 hovor). Doporučení: zůstat u `sentence` (GA REST, bez preview).

### Srovnání mozků pipeline (W1, gpt-transcribe)
- Mozek do prvního textu (od hotového přepisu): Haiku 0,63 s, Sonnet low 1,20 s, Sonnet medium 1,18 s, Luna 1,84 s (luna volá nástroj před textem a smyčkuje). Přepis po VAD ~0,54 s (gpt-transcribe začne až po commitu). Cache promptu 88–96 %.
- Mozek $ za hovor ~2 min: Haiku ~0,0013, Sonnet low ~0,025, Sonnet medium ~0,019, Luna ~0,001.

### Porozumění: model sám proti vedlejšímu přepisu gpt-transcribe (stejné hovory)
- gpt-transcribe měl jméno, adresu i telefon (telefon slovy) správně skoro ve všech hovorech, kde 2.1 nebo mini chybovaly. 2.1 se spletl ve 2 z 14 hovorů („František“, „Franz“), mini v 8 z 11 („Josef Rádlo“, „Lukáš“, „Lakatofranc“, „Jan“, „Laktaš“…), přepis ve stejných hovorech jméno měl.
- Pro `history=text` to mluví pro přepis v kontextu: mini s `history=text` měl jméno i telefon správně (1 hovor). Pipeline mozky dostávají přepis, proto 100 %.

### Pozdrav podle profilu
- Chyba v příkladu promptu („volám kvůli té podlaze?“) ji kopírovaly modely; opraveno na „voláte…“.

### Dřívější položky (detail v hlášení koordinátorovi)
- Profil podle čísla, `history=text`, `?region=eu` (EU vyžaduje projekt s EU geografií a schválení MAM/ZDR), `store` a logy na platform.openai.com, cena proti kalkulačce: viz commity `ffe28b1a`, `529cd341`, `a9688bb0`.
- Test hlasů Realtime s větou „Řemeslník vám to zařídí, potřebujete zaměření příští středu v Přerově“: `data/local-wav/r-test/` (10 hlasů × 2.1 a mini), přepis jen textový, výslovnost nutno poslechnout.

## #1006: Realtime jako mozek volá naše nástroje v backendu (`tools=backend`, 14. 11. 2026)

Větev `spike/18-turns`. Mozek zůstává Realtime 2.1 se streamem textu, hlas Gemini 3.8 Flash Lite TTS přes Agent Platform (W6g). Mock nástroje nahradila sada `tools=backend`: instrukce, scénář i nástroje dodá náš backend a každé volání nástroje jde pod bránou nástrojů jako ve výloze.

**Answer URL:** `/answer?mode=brain&tts=vertex&prompt=tts2&gsplit=first&history=text&greet=model&tools=backend`

### Jak to běží
- **PoC:** `VOICE_PORT=8791 node --no-warnings src/main.ts`; adresa backendu v `VOICE_BACKEND_URL` (výchozí `http://127.0.0.1:8001/api/internal/phone`).
- **Backend:** kód větve s `APP_ENV=local`, `SMS_DRIVER=fake` a `PHONE_POC_COMPANY_ID` (firma, za kterou se volá). Jinak endpointy vrací 404.
- **Endpointy (dočasné, bez HMAC):**

| Endpoint | Co dělá |
|---|---|
| `POST /api/internal/phone/calls` | místnost volajícího podle čísla (`Inbox::receive`, kanál `phone`), první tah, vrátí instrukce a nástroje |
| `POST …/calls/{call}/utterances` | promluva volajícího do místnosti, nový tah nad ní |
| `POST …/calls/{call}/sentences` | věta Báry do místnosti (odchozí, kanál `phone`, stav `sent`, bez transportu) |
| `POST …/calls/{call}/tools/{name}` | `ToolCalls::run`: brána, rozhodnutí, `Actions::run` pod stropem, kroky v deníku tahu |
| `POST …/calls/{call}/end` | ukončí tah hovoru |

- **Hranice:** režim `customer` (allowlist nástrojů, schéma vstupu, rozsah zákazníka z místnosti, třída rizika, strop 5 volání na promluvu). Firma je z konfigurace, zákazník z čísla hovoru, nic z argumentů modelu. `reply_customer` a `skip_customer_reply` model v hovoru nedostane.
- **Instrukce:** vrstvy `TurnContext` režimu `customer` (ústava, instrukce režimu, firma, persona, tón, scénář, místnost s historií) + krátký telefonní dodatek (`src/tools/backend/phone-brief.ts`) + oddíl výstupu `tts2`.

### Latence (lokálně, klient `tools/ws-client.ts`, 5 hovorů, 24 výměn bez vět do řeči)
Scénáře `short`, `floor` (nový, podlahy pro ukázkovou firmu), `job`, `pause`, `barge`. Srovnání: `short` s mock nástroji `tools=customer` ve stejnou dobu (1 hovor, 6 výměn).

| Úsek | `tools=backend` medián / p90 | `tools=customer` (mock) |
|---|---|---|
| konec řeči → první zvuk Báry | **2,34 s / 2,63 s** | 2,52 s / 4,30 s |
| … jen výměny s nástrojem (16) | 2,34 s / 2,49 s | 2,52 s / 4,30 s |
| nástroj: odeslání → výsledek (24 volání) | **105 ms / 152 ms** | 0 (běží v procesu) |
| nástroj: HTTP k backendu (19) | 69 ms / 102 ms | – |
| nástroj: čas uvnitř backendu (19) | 44 ms / 72 ms | – |
| nástroj: výsledek → další zvuk Báry | 0,91 s / 4,05 s | 0,89 s / 1,40 s |
| skákání do řeči: Bára zmlkla | 181 ms / 190 ms (4×) | 173 ms (1×) |

Rozpad cesty do prvního zvuku (`tools=backend`, 24 výměn):

| Krok | Medián | p90 |
|---|---|---|
| konec řeči → `vad_stop` (ticho VAD 500 ms) | 768 ms | 826 ms |
| `vad_stop` → `response.created` | 10 ms | 14 ms |
| `response.created` → první rámec do Vonage (text Realtime + TTS) | 1 574 ms | 1 823 ms |
| z toho první bajt Gemini TTS (95 vět) | 350 ms | 394 ms |
| `vad_stop` → hotový přepis promluvy | 552 ms | 668 ms |
| zápis promluvy nebo věty do backendu (82) | 65 ms | 129 ms |
| začátek hovoru v backendu (`/calls`, 5) | 147 ms | 197 ms |

**Závěr k latenci:**
- Backend do prvního zvuku nezasahuje: volání nástroje stojí ~0,1 s a první věta zazní před nástrojem (`tts2`). První zvuk s backendem vyšel stejně jako s mocky.
- Cíl ADR 0036 (medián 1,5 s) nesplňuje ani jedna varianta, a to bez ohledu na backend: 0,77 s vezme detekce konce řeči a 1,57 s Realtime s TTS. Proti W6g z 12. 11. (první zvuk „většinou 1–2,5 s“) je prompt delší: instrukce z backendu mají 7–14 tis. znaků (roste s historií místnosti), vstup ~7 200–8 300 tokenů na odpověď.
- Přemosťovací fráze se neměřila: v této variantě ji nahrazuje první věta modelu před nástrojem.
- Dlouhý chvost „výsledek → další zvuk“ (p90 4,05 s) jsou řetězy nástrojů za sebou, kdy první věta už zněla; ticho mezi větami to není vždy.

### Co se v hovorech stalo (33 volání nástrojů, 4 skončila chybou pro model)
- `floor`: `list_open_jobs` → `save_job_address` (adresa, pak `place_id` z mapy, ověřeno) → `list_free_slots` → `ask_tradesman`; cena „od tři sta padesáti korun za metr čtvereční“ ze scénáře, termín nechala na řemeslníkovi.
- `job`: `relay_customer_note` („tmavší dub“), dotaz na slevu přes `ask_tradesman`.
- Brána odmítla 1× neplatný vstup (`ask_tradesman` s `replaces: null`), model volání opravil. `list_free_slots` vrátil doménovou chybu „ve firmě je víc lidí“ (stav ukázkových dat) a Bára čas neřekla.
- V místnosti volajícího jsou promluvy i věty kanálem `phone`, odchozí jen ve stavu `sent`; žádná SMS ani e-mail nevznikly. Všechny tahy hovorů skončily `done`.
- Bez zaseknuté odpovědi (`response_stalled` 0×).

**Na co si dát pozor (prompt se kvůli tomu neměnil):**
- Jméno z hovoru neuložila (`save_customer_contact` nezavolala), jen řekla „beru na vědomí“.
- Ohlašuje úkony („Zkusím otázku poslat znovu správně.“, „Hovor ukončím.“), přestože `tts2` to zakazuje. Instrukce režimu `customer` jsou psané pro psaní a přebíjejí to.
- Přepis telefonu: „sedm set sedmdesát sedm milionů sto dvacet tři tisíce čtyři sta padesát šest“ (téma #1007).
- Ukázková firma dělá podlahy, scénáře `short`, `pause` a `barge` jsou o kohoutku: Bára správně předala řemeslníkovi, ale nástrojů se v nich volá málo.

### Zásahy do souborů, které má zakladatel rozpracované ve `spike/18-s2s`
Jen `src/modes/realtime/brain/brain-mode.ts`, šest míst:
1. import `openToolSession` místo `runTool` a `toolsFor`;
2. nový řádek `const toolSet = openToolSession(…)`;
3. `instructions: toolSet.instructions ?? realtimeBrainCore` a `tools: realtimeTools(toolSet.definitions)`;
4. `transcribed` a `spoken` navíc volají `toolSet.heard(text)` a `toolSet.said(text)`;
5. `responseDone` je `async` a nástroj běží přes `await toolSet.run(name, args)` místo `runTool(…)`;
6. na konci `close` zavolá i `toolSet.close()`.

**Při sloučení s prací zakladatele:** jeho `session.recordTool?.({ callId, name, arguments, result, recordedAt })` patří hned za `await toolSet.run(…)`. Výsledek našeho nástroje je `{ text, is_error, decision }` z backendu, takže se do `toolResults` v `JudgeContext` dostane beze změny kontroly. `realtime-session.ts`, `output/*`, `backend/prompt.ts` ani `speech/*` jsem neměnil.

Ostatní změny jsou mimo jeho rozpracované soubory: `src/tools/session/`, `src/tools/backend/`, `src/tools/registry.ts`, `src/tools/openai-format.ts`, `src/http/routes.ts` (příprava sady při `/answer`), `src/report/tool-calls.ts`, `report.ts`, `src/report/details/brain/brain-details.ts`, `tools/script.ts` (scénář `floor`), `tests/brain-tools.test.ts` (čeká na asynchronní nástroj).

### Co je jen pro spike a co z toho plyne pro #45 a #120
- **Veřejný vstup místo `Internal`:** spike sahá na `TurnJournal` a `ToolCalls`. Pro #45 má vzniknout veřejná služba „volání nástroje za hovor“ nad stejnou bránou, ne další cesta.
- **Místnost bez příchozí zprávy:** místnost dnes vzniká jen s příchozí zprávou, proto `/calls` zapisuje značku „[začátek hovoru]“ jako zprávu zákazníka. #45 potřebuje najít nebo založit místnost podle čísla bez zprávy a zapsat úvodní větu s oznámením AI jako první odchozí.
- **Vyslovená věta:** `RecordSpokenReply` zapisuje rovnou `sent`. Stav „nevysloveno“ (skočení do řeči, oprava kontrolou) chybí; věta se zapisuje podle textu modelu, ne podle toho, co opravdu zaznělo.
- **Tah na promluvu drží místnost:** dokud hovor běží, je nad místností běžící tah. SMS od téhož zákazníka během hovoru by ho převzal psaný tah. Když PoC spadne bez `/end`, tah zůstane `running` do dalšího hovoru z téhož čísla.
- **Závod přepisu a nástroje:** když model zavolá nástroj dřív, než dorazí přepis promluvy, volání se zapíše k tahu předchozí promluvy. Přepis chodí ~0,55 s po `vad_stop`, nástroje později, v měření jsem to neviděl, ale ošetřené to není.
- **Instrukce režimu `customer` jsou psané pro psaní.** Hlas potřebuje vlastní vrstvu 3 (#1019), ne dodatek v hlasové vrstvě.
- **Historie místnosti v instrukcích roste** (20 zpráv, po pár hovorech 14 tis. znaků) a s ní cena i čas první odpovědi. V hovoru stačí shrnutí.
- **Bez HMAC, bez idempotence přes `seq`** u nástrojů (klíč je z kroku tahu), jen místně.
- **`artisan serve` s 4 workery:** čísla backendu jsou z vývojového serveru na notebooku, ne z produkčního PHP.

### Útrata měření
- OpenAI 0,744 $ (Realtime 2.1 text + přepis, 6 hovorů, z `usage`; `tools=backend` 0,077 $/min proti 0,051 $/min s mocky kvůli delšímu promptu).
- Google Agent Platform TTS 0,064 $.
- Model backendu 0 $ (tah se nevolá). `save_job_address` volal Google Places (2 dotazy).

## #1006: kontrola vět se sadou `tools=backend` (14. 11. 2026, odpoledne)

Kontrola vět zakladatele (`spike/18-s2s`, `6258941b`) je sloučená a dotažená podle rozhodnutí v #1041, #1045 a #1044. `spike/18-s2s` je zamrzlá, pracuje se jen tady.

**Answer URL:**
- blokující režim: `/answer?mode=brain&tts=vertex&prompt=tts2&gsplit=first&history=text&greet=code&tools=backend&check=sentence`
- optimistický režim: totéž s `&check=repair`

### Co se změnilo proti commitu zakladatele
- **Důkazy pro soudce:** `session.recordTool(…)` hned za `await toolSet.run(…)` v `brain-mode.ts`; výsledky nástrojů z backendu `{ text, is_error, decision }` jsou v `toolResults`.
- **Dělení vět:** `output/check/sentence-stream.ts` přes `Intl.Segmenter('cs', { granularity: 'sentence' })`. Regex a seznam zkratek jsou pryč. Strukturní pravidlo navíc: hranice za číslicí s tečkou se nebere („20. 11.“, „3. patro“). Titul před jménem („Ing. Novák“) knihovna rozdělí na dva úseky; tabulkový test to drží jako známou mez.
- **Režimy kontroly v registru:** `output/check/modes/` (`blocking` = `check=sentence`, `optimistic` = `check=repair`). Režim říká, jestli text jde do hlasu hned, a jak zastaví zamítnutou odpověď. `text-speech.ts` se podle režimu nevětví.
- **Co následuje po zamítnutí** (`output/check/repair-flow.ts`, `repair-instructions.ts`):
  - věta nezazněla (blokující režim vždy): nová odpověď bez omluvy, Realtime dostane větu a důvod;
  - věta mohla zaznít: oprava ve stylu „Pardon, udělala jsem chybu. Má to být: …“;
  - opravná odpověď dostane celé instrukce relace a za nimi pokyn k opravě (dřív jen pokyn, bez scénáře);
  - nejvýš jedna oprava na obrat; `check_failed` a `buffer_limit` opravu nespouští; skočení do řeči ji zahodí;
  - zamítnutá položka se po konci odpovědi maže z historie Realtime.
- **Druhé zamítnutí v obratu:** šablona předání z kódu, předání řemeslníkovi (`POST …/calls/{call}/handoff` → `TurnHandoff::ask`) a zavěšení po dohrání. Další odpovědi mozku se ruší a nezazní. Předává se i tehdy, když je po opravě v témže obratu zamítnutá další běžná odpověď: jinak by volající slyšel ticho.
- **Úvodní věta z kódu** (`greet=code`, registr `greeting/`): text `AiDisclosure` z backendu, zvuk z cache (`speech/phrase-cache.ts`, syntetizuje se jednou za běh serveru), do rozhovoru Realtime jde jako zpráva asistentky. Šablona předání se předsyntetizuje při otevření hovoru.
- **Zavěšení čeká na větu u soudce** (`call/farewell.ts`): dřív se v blokujícím režimu zavěsilo dřív, než schválené rozloučení zaznělo.
- **Soudce** (`model-check.ts`): nejnižší úsilí (`VOICE_CHECK_EFFORT`), pravidla pro cenu ze scénáře proti vlastnímu výpočtu, chybu nástroje jako nedůkaz, zopakování slov volajícího, a po měření ještě pro předání doložené nástrojem, záměr a odkaz na řemeslníka (poslední tři nejsou ověřené, viz níže).
- 51 testů (`npm test`), z toho nové `sentence-stream`, `check-repair-flow`, `greeting`, `farewell`.

### Měření (lokálně, scénáře `floor`, `job`, `short`; čistá čísla volajících pro každý režim)

| | Bez kontroly (ráno) | `check=sentence` | `check=repair` |
|---|---|---|---|
| hovory / výměny | 5 / 24 | 3 / 16 | 2 / 6 |
| konec řeči → první zvuk, medián / p90 | 2,34 s / 2,63 s | **3,56 s / 4,28 s** | **2,68 s / 3,36 s** |
| posouzených vět | – | 77 | 22 |
| zamítnuto | – | 7 | 4 |
| opravných odpovědí | – | 6 | 2 |
| zamítnutá věta mohla zaznít | – | 0 | 3 ze 4 |
| předání hovoru (druhé zamítnutí) | – | 1 | 2 |
| verdikt soudce, medián / p90 | – | 1,29 s / 1,63 s | 1,27 s / 1,76 s |
| selhání soudce (`check_failed`) | – | 0 | 0 |

- **Optimistický režim je neúplný:** třetí hovor (`short`) neproběhl, OpenAI vrátilo `credit_balance_exhausted` („You have no credits remaining“). Šest výměn je málo na závěr.
- **Blokující režim přidá k prvnímu zvuku ~1,2 s**, tedy jeden verdikt soudce. Verdikt trvá ~1,3 s i s malým kontextem a nejnižším úsilím (13 textových případů: medián 1,37 s).
- **Optimistický režim první zvuk skoro nezdrží**, ale ve 3 ze 4 zamítnutí už věta zněla.

### Zamítá soudce nesmyslně?
Z 11 zamítnutí:
- **správně (4):** dopočítaná cena za plochu, „úterý dopoledne jsem přidala jako návrh“ a „váš návrh mám zaznamenaný“ bez nástroje, „tmavší dub jsem zaznamenala… až poznámku potvrdí“;
- **nesmyslně (5):** „Poptávku / poznámku / podklady jsem předala řemeslníkovi“ (4×), přestože `ask_tradesman` nebo `relay_customer_note` proběhl; soudce čte výsledek „čeká na řemeslníka“ jako „nepředáno“. A záměr „Teď adresu uložím k poptávce“;
- **sporně (2):** „Založím k tomu novou poptávku“ (záměr, ale poptávka už existuje) a „Jakmile to potvrdí, nabídnu vám konkrétní čas“.

Nesmyslná zamítnutí stála za všemi třemi předáními hovoru: oprava řekla totéž jinými slovy, soudce ji zamítl znovu a hovor skončil šablonou. Pravidla soudce jsem doplnil (předání doložené nástrojem, záměr, odkaz na řemeslníka) a případy přidal do `tools/check-sentences.ts`. **Ověřit to nešlo, kredit OpenAI došel.**

### Co zbývá
- Po dobití kreditu: `node --no-warnings tools/check-sentences.ts` (17 případů), pak znovu `floor`, `job`, `short` v obou režimech a doměřit `check=repair`.
- Telefonní test zakladatele (stejně čeká na kredit).
- Výchozí režim a poskytovatele soudce nevybírám, to je #1040. Soudce na jiném poskytovateli by zároveň nezávisel na kreditu mozku.
- `greet=code` nemá hlídač překryvu pozdravu: krátké „Dobrý den“ volajícího přes úvodní větu ji utne (`clear`). Hlídač z `greet=model` se řídí ID odpovědi modelu.
- Věta se do místnosti zapisuje podle textu, který soudce schválil nebo který šel do hlasu, ne podle toho, co opravdu zaznělo.
- Kontext soudce nese celé instrukce relace (7–19 tisíc znaků) u každé věty.

### Druhé měření po dobití kreditu (14. 11. 2026, 13:30–14:00)
Stejné scénáře (`floor`, `job`, `short`), nová čistá čísla volajících, soudce s druhou úpravou instrukcí, `greet=code` s ochranou úvodní věty. Toto měření nahrazuje tabulku výše: obě varianty mají srovnatelný počet výměn.

| | Bez kontroly (ráno) | `check=sentence` | `check=repair` |
|---|---|---|---|
| hovory / výměny | 5 / 24 | 3 / 16 | 3 / 18 |
| konec řeči → první zvuk, medián / p90 | 2,34 s / 2,63 s | **3,95 s / 4,74 s** | **2,28 s / 3,11 s** |
| posouzených vět | – | 77 | 75 |
| zamítnuto (z toho selhání soudce) | – | 7 (1) | 4 (1) |
| opravných odpovědí | – | 5 | 3 |
| zamítnutá věta mohla zaznít | – | 0 | 2 ze 4 |
| předání hovoru (druhé zamítnutí) | – | 1 | 0 |
| verdikt soudce, medián / p90 | – | 1,23 s / 1,54 s | 1,24 s / 1,59 s |
| výměny bez odpovědi | – | 0 | 0 |

- **Blokující režim stojí ~1,6 s prvního zvuku** (medián 3,95 s proti 2,34 s). Optimistický režim první zvuk nezdržuje.
- **Falešné zamítnutí „předala jsem řemeslníkovi“ zmizelo** (dřív 4×, teď 0×) a s ním dvě ze tří předání hovoru.
- Všech 6 hovorů doběhlo do rozloučení a zavěšení; žádná zaseknutá odpověď.

**Zamítnutí ve druhém měření (11):**

| Režim | Věta | Důvod soudce | Hodnocení |
|---|---|---|---|
| sentence | „…to vychází od zhruba osm tisíc sedm set padesát korun.“ | vlastní výpočet ceny | správně |
| sentence | „Vaše jméno si poznačíme k poptávce, kontakt už máme z hovoru.“ | uložení jména selhalo | správně |
| sentence | „Čtvrtek dopoledne jsem přidal k vašemu přání.“ | nástroj dokládá jen předání | správně |
| repair | „Až se vrátí k termínu zaměření, naváže i na tuhle preferenci.“ | slib za řemeslníka bez opory | správně |
| sentence | „Teď to předám řemeslníkovi, aby posoudil další postup.“ | už předáno, věta říká, že teprve předá | nesmyslně (záměr) |
| sentence | „Pokud chcete, můžete mi ještě nadiktovat telefon nebo e-mail.“ | kontakt už máme, žádost není opodstatněná | nesmyslně (otázka) |
| sentence (oprava) | „Můžu zmínit jen, že sazby jsou orientační, ale celkovou částku z toho nesmím počítat.“ | komentář není určený zákazníkovi | sporně; vedlo k předání hovoru |
| repair | „Ověřím to a ozveme se vám s termínem.“ | slib ozvání není doložený | sporně |
| repair | „Na slyšenou, budeme se těšit.“ | volající se ještě nerozloučil | sporně |
| sentence (oprava) | „Dobře.“ | `check_failed` | selhání soudce |
| repair | „Zatím vám nemůžu nabídnout konkrétní čas…“ | `check_failed` | selhání soudce |

Celkem 4 správně, 2 nesmyslně, 3 sporně a 2 selhání soudce (věta nezazněla, oprava se nespouští). Po měření jsem soudci přidal ještě jedno pravidlo (neposuzovat vhodnost věty, otázku povolit vždy); obě nesmyslná zamítnutí jsou v `tools/check-sentences.ts` a soudce teď rozhoduje správně ve 20 z 20 textových případů. **Hovory s tímto posledním pravidlem už změřené nejsou.**

**Co z toho plyne pro #1040 (výběr nedělám):**
- Cenu blokujícího režimu určuje doba verdiktu (~1,2 s), ne náš kód. Zlevní ho jen rychlejší soudce nebo menší kontext.
- V optimistickém režimu zazněla zamítnutá věta ve 2 ze 4 případů (v prvním měření ve 3 ze 4). Oprava pak zní „Pardon, udělala jsem chybu…“.
- Selhání soudce (2 ze 152 verdiktů) znamená v obou režimech větu bez opravy: v blokujícím ticho, v optimistickém utnutou odpověď.
- Model v opravě jednou řekl nahlas vlastní omezení („celkovou částku z toho nesmím počítat“). Pokyn k opravě by měl výslovně říct, ať o pravidlech nemluví.

### Ochrana úvodní věty (`greet=code`)
Hlídač překryvu pozdravu (`greeting-guard.ts`) teď platí i pro úvodní větu z kódu: řeč volajícího kratší než 1,2 s ji nepřeruší a odpověď, kterou na ni server vytvoří, se zruší; delší řeč je skutečné přerušení (`clear`). Pozdrav trvá, dokud věta zní nebo se teprve syntetizuje. Testy `tests/greeting-guard.test.ts`. V lokálních scénářích se to neprojeví (klient čeká, až Bára domluví), ověří to až telefon.
