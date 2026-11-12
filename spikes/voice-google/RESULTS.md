# Spike #18 Google – průběžné výsledky

Jen Gemini API (`generativelanguage.googleapis.com`, klíč z AI Studia), žádný Vertex ani Cloud TTS (rozhodnutí zakladatele).
Lokální měření bez telefonu: testovací klient ze s2s (`tools/client.ts` → `voice-s2s/tools/ws-client.ts`), věty z `say -v Zuzana`,
stejné scénáře jako s2s (`short`, `job`, `r`, `barge` se skočením v ~30/50/80 %). „Konec řeči“ = skutečný konec věty v klientovi.
Cena z `usageMetadata` (Live je posílá po každé generaci a pokaždé účtuje celý kontext), ceník aistudio.google.com/docs/pricing
k 12. 11. 2026. Malé vzorky (1–3 hovory na řádek): čísla jsou orientační.

Spuštění: `node src/main.ts` (127.0.0.1:8790), `node tools/client.ts gemini 3500 short [barge=mai&…]`, `node tools/report.ts`.
`node_modules` je odkaz na `voice-s2s/node_modules` (jen `ws` a `typescript`), nic se neinstalovalo.

Stav k 12. 11. 2026. Doplňuje se po každé položce.

## Tabulka workflow (sloupce jako hlavní tabulka matice)

| # | Workflow | Detekce skočení | 1. zvuk / obsah | Ticho po skočení | Porozumění | Nástroje | Ř | $/min | Telefon |
|---|---|---|---|---|---|---|---|---|---|
| W9 | Gemini Live `gemini-3.8-live` jako mozek i hlas (hlas Kore) | own / MAI | 1,60 / 1,60 s, p90 1,92 s (short, 4 hovory); job 1,57 s, r 1,72 s, barge 1,25–1,44 s | own 0,17 s (p90 0,18–0,19); MAI nikdy nebyl první, 0,14 s je zásluha Live | jméno 2/5, telefon 3/5, adresa 2/5 (2× vymyšlená ulice „Karlova 123“, „Dlouhá 123“, 1× jen „123 Praha 2“); `r` ✓ | `job`: dny z ISO dat posunuté (17. 11. úterý → „pondělí“), bez `hold_appointment` a `list_visits`, poznámka ✓, sleva nic nevymyslel ✓; `r`: sám zavolal `end_call` uprostřed hovoru; mužský rod („rád pomůžu“, „poznamenal jsem“); „Mhm.“ ji zastaví | hlas Gemini: podle zakladatele dobré Ř | 0,039–0,056 (z usage, placený ceník) | ⏳ |
| W6g | Realtime 2.1 text → Gemini TTS po větách (`?mode=brain&tts=gemini`, s2s 8789), Kore | own (Realtime VAD) | výchozí prompt + Lite: short 2,36–2,91 s, job 1,99–2,65 s, r 2,15–3,87 s; `prompt=tts2` + Flash: short 2,66–3,11 s, job 2,25–3,34 s (tah se 2 nástroji 5,1 s) | 0,195 s | jako Realtime W6 (gpt-transcribe) | job: všechny nástroje správně (list_visits, list_free_slots, hold, note, ask_tradesman, end_call); s výchozím promptem čte nahlas věty z textOutputPreamble („Hovor ukončím a rozloučím se“) | Gemini TTS: dobré Ř (zakladatel) | OpenAI 0,034–0,042 + TTS 0,005–0,007 (do 31. 12. 2026), TTS ×2 od 1. 1. 2027 | ⏳ |
| W10 | Gemini Live jen text → Azure Vlasta | – | ❌ nestavěno | | | | | | |
| W1g | MAI / gpt-transcribe → Gemini Flash → Vlasta | – | ❌ nestavěno (viz níže; místo toho W6g) | | | | | | |

## Zjištění po položkách

### W9 Gemini Live jako mozek i hlas (`?mode=gemini`, 12. 11.)
- Model `gemini-3.8-live` (aktuální native audio podle docs/live-api/capabilities). Stejný prompt Báry jako Realtime B1 (`realtimeBrainInstructions` včetně Language and Pronunciation), profil podle čísla, mock nástroje přes `functionDeclarations` (`parametersJsonSchema`), odpovědi `toolResponse`. Zvuk volajícího jde bez převzorkování (`audio/pcm;rate=16000`), hlas Báry 24 → 16 kHz. Automatická detekce aktivity, `silenceDurationMs` 500.
- Latence: první zvuk 1,25–1,7 s (medián short 1,60 s, p90 1,92 s), obsah hned (žádné překlenutí). Volání nástroje latenci skoro nezvyšuje (1,59 s). 3.8 Live si `thinkingLevel` nastavit nenechá (docs), přesto myslí (`thoughtsTokenCount` 50–130 na generaci).
- Skákání do řeči: `serverContent.interrupted` → zahodit frontu + `clear`, Bára zmlkne za 0,17–0,19 s. S `barge=mai` MAI ani jednou nebyl první (Live zastaví za ~0,15 s, MAI pošle interim až za ~0,8 s), stejně jako u Realtime. „Mhm.“ do řeči Báru zastaví (own i mai).
- Porozumění je slabší než u Realtime 2.1: jméno „Ferenc Lakatoš“ ze `say` slyší jako „Emmanuel Seference Lacatoš“ (3× z 5), ve větě s „Počkejte, jmenuju se…“ správně. Adresa: Live po „Bydlím na adrese“ (pauza) začne odpovídat, volající ho přeruší a slovo „Vinohradská“ se ze vstupu ztratí (přepis vstupu „bydlím na adrese“ + „123 Praha 2“); model pak ulici **vymyslí** („Karlova 123“, „Dlouhá 123“). S `silenceDurationMs` 800 (1 hovor) totéž, jen bez vymyšlení („123 Praha 2“). Telefon 3/5 („777123400“, „777 123 450“).
- Nástroje: `short` vždy `record_inquiry` průběžně se všemi údaji a `check_availability` ✓. `job`: pozdrav jménem a „voláte ohledně toho zítřejšího zaměření?“ ✓ (profil), `list_free_slots` ✓, ale dny z ISO dat posunuté o den, termín nezamluvil, poznámka `relay_customer_note` ✓, slevu odmítl bez vymýšlení ✓. `r`: po třetí větě sám ukončil hovor (`end_call`), volající ještě mluvil.
- Cena z usage: ~0,05 $/min. Live posílá `usageMetadata` po každé generaci a pokaždé účtuje celý kontext (text i zvuk volajícího), cache v usage není; volání nástroje = další generace. Dráž než W4 by to bylo jen u dlouhých hovorů (kontext roste).
- Free Tier (původní klíč) občas odmítne session hned po setupu (1011 „Resource has been exhausted“); režim to zkusí znovu (3×).
- Nahrávky: `data/local-wav/local-gemini-short-1794482883672.wav`, `…-job-1794482320048.wav`, `…-r-1794482420367.wav`, `…-barge-1794482473187.wav` (own), `…-barge-1794482550020.wav` (mai).

### W10 Gemini Live jen text → Vlasta: nejde
Native audio modely Live API umí jen výstup `AUDIO`; text je jen přepis výstupu (`outputAudioTranscription`), docs/live-api/capabilities „Native audio models support only the AUDIO response modality“. Nestavěno.

### W1g Gemini Flash jako mozek ve skládačce: nestavěno
Registr mozků v s2s (`src/brains/brain.ts`) je uzavřený objekt bez možnosti registrace zvenku; přidat Gemini do režimu `pipeline` bez změny jejich kódu nejde. Vlastní pipeline by zdvojila `pipeline-mode.ts`. Později (12. 11.) jsem do s2s směl psát, ale priorita přešla na hybrid W6g (zakladatel: „zkusit výsledek gemini tts s realtime transcribem“); Gemini jako textový mozek zůstává nezměřený.

### Test Ř (krok 1)
- Věta „Řemeslník vám to zařídí, potřebujete zaměření příští středu v Přerově.“, 30 hlasů × Live (`gemini-3.8-live`, `-extended-thinking`, `gemini-3.1-flash-live-preview`, `gemini-2.5-flash-native-audio-preview-12-2025`) a TTS (`gemini-3.8-flash-tts` 14 hlasů, `gemini-3.8-flash-lite-tts` 13 hlasů; zbytek zastavil limit Free Tier 10 požadavků denně). Poslech `data/r-test/<model>.m4a`.
- TTS přes Interactions API s anotací `speech_metadata` (styl „mluv česky s rodilou českou výslovností“); pokyn v textu `generateContent` model čte nahlas.
- Extended Thinking na `realtimeInput.text` řekne jen překlenutí („Podívám se na to.“); větu vysloví s `clientContent` „Vyslov přesně: …“.
- Zakladatel po poslechu: Gemini má dobré Ř.

### W6g Realtime 2.1 text → Gemini TTS (hybrid, `tts=gemini`, 12. 11.)
- Výstupní modul `tts=gemini` v s2s (`src/modes/realtime/output/gemini-text.ts`) nad kanálem `voice-google/src/speech/gemini-channel.ts`: delty textu → segmenty → `streamGenerateContent?alt=sse` (L16 24 kHz → 16 kHz), segmenty se syntetizují souběžně a hrají v pořadí. Volby `&gmodel=`, `&gvoice=`, `&gapi=generate|interactions`, `&gsplit=sentence|first`. Skákání do řeči zruší požadavky i frontu (0,195 s).
- Latence TTS na 10 větách Báry (Kore, `tools/tts/latency.ts`, `data/tts-latency-kore.log`):

| Hlas | 1. zvuk medián / p90 | celá věta | tok/s | $/min řeči 2026 | $/min řeči 2027 |
|---|---|---|---|---|---|
| Gemini Lite `generate` | 0,53 / 0,65 s | 1,30 s | 25 | 0,0091 | 0,018 |
| Gemini Flash `generate` | 0,62 / 0,87 s | 1,91 s | 25 | 0,0136 | 0,027 |
| Gemini Lite `interactions` (se stylem) | 1,85 / 2,04 s | 3,63 s | 25 | 0,0091 | 0,018 |
| Gemini Flash `interactions` | 2,22 / 2,52 s | 4,29 s | 25 | 0,0137 | 0,027 |
| Azure Vlasta +15 % | 0,22 / 0,29 s | 0,36 s | – | 0,0112 | 0,0112 |

  Ceník (aistudio.google.com/docs/pricing, 12. 11.): Flash TTS 0,5 $ vstup / 9 $ za 1M audio tokenů do 31. 12. 2026, od 1. 1. 2027 1 / 18 $; Lite 0,5 / 6 $, od 2027 1 / 12 $. Zvuk = přesně 25 tokenů za sekundu. `generate` neumí styl (systemInstruction odmítne, pokyn v textu přečte), `interactions` umí `speech_metadata`, ale je o ~1,3 s pomalejší.
- Za hovor (Bára mluví asi třetinu času): TTS 0,005–0,007 $/min hovoru (2026), OpenAI Realtime text 0,034–0,042 $/min. V hovoru je první bajt TTS 0,4–0,6 s (Lite) a 0,6–0,9 s (Flash).

### Opakování „listopadu“ (hypotéza zakladatele) a `&prompt=tts`
- Příčina: SentenceChunker dělí za tečkou po řadové číslovce („pátek 20.“), hlas pak dostane osamocené zlomky a doplňuje k nim slova. Test úseků (`tools/tts/fragment-check.ts`, syntéza → Azure STT): Lite přidal „listopadu“ za „…případně pátek 20.“ ve 2 ze 3 pokusů; Flash k „listopadu odpoledne.“ přidal „čtrnáctého“, k „listopadu dopoledne…“ „osmnáctého“. Lite osamocený zlomek nedoplnil.
- Oprava promptem, ne regexem: `&prompt=tts` nahradí u textových výstupů (hybrid `tts=azure|gemini`, pipeline, mozek režimu voice) oddíl jazyka a textOutputPreamble oddílem „Spoken output“ ze spikes/voice-prompt (import, ne kopie; `voice-s2s/src/backend/output-prompt.ts`). Data a čísla pak model píše slovy („pátek dvacátého listopadu odpoledne“) a zlomky po číslovkách nevznikají. **Opakování v nahrávkách s `prompt=tts` i `tts2` zmizelo.**
- `&gsplit=first`: první věta hned, zbytek odpovědi jedním požadavkem (méně požadavků, žádné zlomky). Log `tts_anomaly` (audio tokeny > 2× 1,9 tokenu na znak + 1 s) a `tokens_per_char` u každé syntézy. Krátké věty mají i bez chyby 3–4 tokeny na znak, takže hrubý práh jedno přidané slovo nezachytí; spolehlivě ho ukáže jen STT (fragment-check).
- Regrese latence: s `tts` Realtime volá zápis potichu ještě před první větou (oddíl říká zápis neohlašovat), první zvuk čeká na celé kolo nástroje. `&prompt=tts2` (doplněk manažera: krátká věta před nástrojem, zápis neohlašovat) to vrací. Konec řeči (VAD) → první zvuk v `short`:

| Prompt | TTS | po tazích | věta před nástrojem |
|---|---|---|---|
| výchozí | Lite, po větách | 1,5–2,0 s | ano (preambule) |
| `tts` | Flash, `first` | 2,2–2,9 s (tah s kalendářem 5,5 s) | 1 ze 7 |
| `tts2` | Flash, `first` | 1,8–2,2 s (tah s kalendářem 4,0 s) | 5 ze 7 |

  Zbytek rozdílu proti výchozímu je hlavně Flash místo Lite (+0,2–0,3 s); srovnání `tts2` a výchozího promptu na Lite zbývá (denní limit, viz níže). I s `tts2` model občas ohlásí úkon („Dobře, hovor ukončím a rozloučím se.“) a v jobu se ptá na místo zaměření, které zná z profilu.
- Nahrávky (s2s `data/local-wav/`): výchozí Lite `local-brain-short-1794483430374-gemini-lite-kore.m4a`; `tts` Flash `local-brain-{short-1794484505680,job-1794484626871,r-1794484795094}-gemini-flash-kore-prompt-tts.m4a`; `tts2` Flash `local-brain-{short-1794484968250,job-1794485124135}-gemini-flash-kore-prompt-tts2.m4a`.

### Cena od řemeslníka (rozhodnutí zakladatele „Ano, jen od řemeslníka“)
Pravidlo v `toolRules` (s2s `src/backend/prompt.ts`, platí pro všechny režimy): cenu smí Bára říct jen tu, kterou řemeslník sám uvedl (odpověď na dotaz, nabídka, údaj z nástroje), přesně; vlastní odhad ani slevu nikdy. Ověřeno na j6 z voice-prompt (`node src/run/turns.ts realtime|haiku after j6`): Realtime 3/3 a Haiku 2/2 řeknou „dva tisíce pět set korun včetně daně“ a slevu odmítnou. Výstup nástroje v j6 sám obsahuje nápovědu „smíš říct celou včetně ceny“, takže test není čistě o promptu. V nahraných jobech (ask_tradesman bez ceny) Bára cenu neodhadla.

### Limity Gemini API (429)
- Z chybových zpráv (docs/rate-limits čísla pro TTS modely neuvádí): Tier 1 **10 požadavků za minutu na model** (`generate_requests_per_model`, Flash TTS) a **100 požadavků denně na model** (`generate_requests_per_model_per_day`, Lite i Flash TTS). Limity jsou na projekt, ne na klíč; denní se nulují o půlnoci pacifického času (~9:00 SEČ). Aktuální čísla: ai.dev/rate-limit.
- Hybrid po větách dělá 15–23 požadavků za hovor, s `gsplit=first` 11–18: na Tier 1 jde jeden hovor najednou (a i ten občas narazí na 10 za minutu) a asi 5–6 hovorů denně na model. Pro provoz nepoužitelné.
- Zvýšení: tiery se zvedají automaticky podle útraty (Tier 2: zaplaceno 100 $ a 3 dny od první platby; Tier 3: 1 000 $ a 30 dní), do 10 minut. Tier jsem neměnil.
- Obcházení: méně požadavků (`gsplit=first`, případně celá odpověď jedním požadavkem za cenu latence dalších vět), střídání Lite a Flash, opakování po 429 na druhém modelu. Pro produkci jen vyšší tier.

### Hlasy: Live a TTS
- Live API a TTS berou stejnou sadu 30 předpřipravených hlasů (docs live-api/capabilities, speech-generation); Lite TTS a Flash TTS mají podle speech-generation stejnou sadu. Hlas Kore tedy jde použít stejným jménem v Live (W9) i v TTS (W6g), což sedí na konzistentní hlas postavy z onboardingu.
- Zda zní stejně: stejné jméno je stejná postava, ale Live (native audio) a TTS jsou jiné modely; poslech k porovnání je v `data/r-test/<model>.m4a` (Ř test pro všechny Live modely a část hlasů TTS). Agent poslechem nehodnotí; zakladatel: „všechny zněli dobře“.

### W6 Vlasta: výchozí stav proti `prompt=tts2` + `silence` (12. 11.)
- `&silence=` (s2s `src/speech/azure/silence.ts`): výchozí `on` = zkrácené ticho z voice-prompt (`mstts:silence` Leading-exact 0 ms, Tailing-exact 250 ms), `off` = dřívější stav. `azure=stream` teď tempo posílá (`SpeechSynthesisRequest.rate`; +15 % zkrátí větu z 8,36 s na 7,27 s), ticho tam zůstává výchozí (bez SSML).
- Hybrid Realtime 2.1 → Vlasta +15 %, `history=text`, první zvuk po tazích (report, od skutečného konce věty):

| Varianta | job | r |
|---|---|---|
| výchozí prompt, `silence=off` | 1,68 / 2,35 / 2,20 / 2,19 / 2,30 / 2,02 s | 1,80 / 2,28 / 3,43 / 2,19 / 2,11 s |
| `prompt=tts2`, `silence=on` | 1,46 / 3,44 / 2,73 / 2,74 / 2,18 / 1,97 s | 2,16 / 2,14 / 1,59 / 2,11 / 3,34 s |

  Latenci rozhoduje doba do textu modelu, ne ticho: s `tts2` píše Realtime první text na některých tazích déle (job tah 2: 2,4 s proti 1,3 s), zkrácené ticho ubere ~0,1–0,2 s a v rozptylu modelu zaniká. Jeden hovor na variantu, čísla jsou orientační.
- Obsah: výchozí prompt čte nahlas ohlášení úkonů („Hovor ukončím a rozloučím se.“, „Ukončím hovor.“, „Zapíšu vaše číslo a pak hovor ukončím.“, „Hned to zapíšu jako poptávku.“), data píše číslicemi („čtvrtek 19. listopadu“) a jednou mužský rod („abych to měl správně“). S `tts2` je ohlášení méně (jedno „Dobře, hovor ukončím a rozloučím se.“), data slovy, telefon po číslicích. Opakování slov je vada Gemini TTS, Vlasta zlomky nedoplňuje; u Vlasty dělení „20.“ | „listopadu“ dává jen pauzu uprostřed data, kterou zápis slovy odstraní.
- Nahrávky (s2s `data/local-wav/`): `local-brain-job-1794485502972-vlasta-vychozi.m4a`, `local-brain-r-1794485637584-vlasta-vychozi.m4a`, `local-brain-job-1794485271742-vlasta-prompt-tts2-silence.m4a`, `local-brain-r-1794485384826-vlasta-prompt-tts2-silence.m4a`.

## Cloud TTS (13. 11.)

Klient `src/cloud-tts/` (REST `texttospeech.googleapis.com/v1/text:synthesize`, unary). Klíč API Cloud TTS nepřijímá (HTTP 401 „API keys are not supported by this API“, i `v1beta1`), proto servisní účet: JWT RS256 přes `node:crypto` → access token (`auth.ts`), `Authorization: Bearer` + `x-goog-user-project`. Poslech: `data/cloud-tts/cloud-tts.m4a` (16 hlasů Chirp 3 HD × 4 věty, před každým jméno přes `say`, na konci uložené Gemini 3.8 Kore věta s Ř). Měření `tools/cloud-tts/latency.ts`. Streaming (`StreamingSynthesize`) je jen gRPC, bez nových balíčků nejde; první bajt je u unárního REST skoro celá syntéza.

Výsledek ověření: **Gemini 3.8 Flash / Flash-Lite TTS přes Cloud TTS nejde** (HTTP 400 `The model 'gemini-3.8-flash-tts' is not supported`, i s příponou `-preview`), ač jsou na ceníku. **Gemini 2.5 Flash, 2.5 Flash-Lite preview a 3.1 Flash preview** vrací HTTP 403: `Agent Platform API has not been used in project 599638346010 before or it is disabled` (Vertex AI API `aiplatform.googleapis.com` není v projektu zapnuté; zapnout musí zakladatel). Zatím neměřeno.

| Varianta | Ř | 1. bajt medián / p90 | $/min řeči | Limity |
|---|---|---|---|---|
| Chirp 3 HD cs-CZ Kore (`cs-CZ-Chirp3-HD-Kore`) | k poslechu | 0,46 / 0,54 s (celek 0,50 / 0,58 s, 10 vět) | 0,025 (30 $/1M znaků; 1M znaků zdarma měsíčně) | 200 req/min, 100 streamů (gRPC), vstup 5000 B, bez pauz a vlastní výslovnosti pro cs-CZ |
| Chirp 3 HD ostatní hlasy (Aoede, Leda, Zephyr, Charon, Puck + 10 ženských) | k poslechu | stejný model, neměřeno zvlášť | 0,025 | jako výše |
| Wavenet cs-CZ-B (ženský, ze seznamu hlasů) | k poslechu | 0,24 / 0,30 s | 0,0034 (4 $/1M znaků; 4M zdarma měsíčně) | |
| Standard cs-CZ-B (ženský) | k poslechu | 0,31 / 0,53 s | 0,0034 | |
| Gemini 2.5 Flash TTS (Kore) | blokováno 403 | – | ~0,015 (0,5 $ + 10 $/1M tokenů) | 150 req/min |
| Gemini 2.5 Flash-Lite preview TTS | blokováno 403 | – | ~0,015 | |
| Gemini 3.1 Flash TTS preview | blokováno 403 | – | ~0,030 (1 $ + 20 $) | dynamické |
| Gemini 3.8 Flash / Lite | neplatný model v Cloud TTS (400) | – | 0,014 / 0,009 (2027 ×2) | jen přes Gemini API: 10 req/min a 100/den na Tier 1 |
| (dříve) Gemini 3.8 Lite / Flash přes Gemini API, Azure Vlasta | – | 0,53 / 0,62 s, Vlasta 0,22 s | 0,0091 / 0,0136, Vlasta 0,0112 | |

Chirp Kore vs. Gemini 3.8 Kore na první větě: 5,20 s proti 5,48 s (Lite) a 5,60 s (Flash), tj. Chirp je o 5 až 7 % rychlejší; na 10 větách Báry 13,5 znaku/s (Gemini ~14). Jestli zní stejně, musí poslechnout zakladatel.

Ceny (cloud.google.com/text-to-speech/pricing, 13. 11. 2026; 1 min ≈ 840 znaků ≈ 1500 audio tokenů): Chirp 3 HD 30 $/1M znaků, 1M zdarma měsíčně; Gemini 2.5 Flash/Flash-Lite 0,5 $ text + 10 $/1M audio; 3.1 Flash a 2.5 Pro 1 $ + 20 $; 3.8 Flash 0,5 + 9 $ do 31. 12. 2026, pak 1 + 18 $; 3.8 Lite 0,5 + 6 $, pak 1 + 12 $; Gemini TTS bez free tieru. Kvóty: docs.cloud.google.com/text-to-speech/quotas.
Seznam hlasů (`GET v1|v1beta1/voices?languageCode=cs-CZ`, `tools/cloud-tts/voices.ts`): 32 hlasů, tedy 30 Chirp3-HD (14 ženských, 16 mužských), `cs-CZ-Standard-B` a `cs-CZ-Wavenet-B`; v1 i v1beta1 stejně, žádné pole `modelName` ani Gemini. Bez filtru 2066 hlasů v 63 jazycích. Chirp-HD, Neural2, Studio, Polyglot pro cs-CZ nejsou. Poslech obsahuje i Wavenet B a Standard B.
Útrata testu: ~12 000 znaků (Chirp, Wavenet, Standard), v rámci free tieru 0 $ (nominálně ~0,3 $).

### Cloud TTS: Gemini TTS a streaming (13. 11., po zapnutí Vertex AI API)

Gemini TTS v Cloud TTS (Kore, cs-CZ) funguje: `gemini-2.5-flash-tts`, `gemini-2.5-flash-lite-preview-tts`, `gemini-3.1-flash-tts-preview`. Poslech `data/cloud-tts/cloud-tts.m4a` (zakladatel: „3.1 flash na cloudu je suprovej“). `input.prompt` (styl „Klidná, přátelská česká telefonní asistentka, přirozené tempo.“) funguje, řeč zpomalí o ~5 % (11,1–11,6 proti 11,7 znaku/s), první zvuk nezpomalí.

Streaming: `StreamingSynthesize` přes gRPC (`@grpc/grpc-js` + `@grpc/proto-loader`, nainstaloval zakladatel; proto z googleapis commit `ac683aa7`, `proto/SOURCE.md`). Dokumentace tvrdí, že streaming je jen pro Chirp 3 HD, **v praxi jde i u všech tří Gemini TTS modelů**, i s `prompt` v prvním vstupu (kód `src/cloud-tts/stream.ts`, text jednou zprávou a half-close). Formát PCM 24 kHz.

| Varianta (Kore, 10 vět Báry) | REST první bajt = celek, medián / p90 | gRPC stream první zvuk medián / p90 | stream celek medián / p90 |
|---|---|---|---|
| Chirp 3 HD | 0,46 / 0,54 s | 0,16 / 0,17 s | 0,47 / 0,61 s |
| Gemini 3.1 Flash preview | 3,23 / 3,83 s | 0,78 / 0,89 s | 2,24 / 2,63 s |
| Gemini 3.1 Flash preview + styl | 3,22 / 3,85 s | 0,72 / 0,79 s | 2,03 / 2,70 s |
| Gemini 2.5 Flash | 3,23 / 4,12 s | 0,63 / 0,67 s | 2,31 / 3,42 s |
| Gemini 2.5 Flash + styl | 3,52 / 4,31 s | 0,61 / 0,67 s | 2,95 / 5,13 s |
| Gemini 2.5 Flash-Lite preview | 2,92 / 4,04 s | 0,63 / 0,73 s | 2,28 / 3,33 s |
| Gemini 3.8 Lite přes Gemini API (dříve) | – | 0,53 / 0,65 s | 1,30 s |
| Azure Vlasta (dříve) | – | 0,22 / 0,29 s | 0,36 s |

REST u Gemini je nepoužitelný pro hovor (~3 s), streaming dává první zvuk 0,6–0,8 s, tedy zhruba jako Gemini 3.8 Lite přes Gemini API. Chirp 3 HD streamem 0,16 s je nejrychlejší.

Ceny 3.1 Flash preview: 1 $/1M textových tokenů + 20 $/1M audio tokenů (25 tok/s), tj. ~0,03 $/min řeči; bez free tieru; od 1. 1. 2027 se neuvádí změna. Limit: dokumentace uvádí „dynamické limity (Standard PayGo)“ bez čísla. Dávka 30 souběžných REST požadavků na 3.1 Flash proběhla bez jediné chyby (30/30, 1,4–2,9 s), 429 jsem nevyvolal; skutečný strop neznám.

Útrata Cloud TTS: Gemini modely ~0,3 $ (bez free tieru), Chirp/Wavenet/Standard ve free tieru.

### Hybrid `tts=vertex`: Gemini 3.8 TTS přes Agent Platform (13. 11.)

Adaptér `tts=vertex` (voice-s2s `output/vertex-text.ts`) vedle `gemini`: tentýž kanál (`gemini-channel.ts`) a jádro `streamGenerate` (`gemini/tts/generate.ts`), liší se jen host (`aiplatform.eu.rep.googleapis.com` | `aiplatform.googleapis.com`), Bearer ze servisního účtu (`cloud-tts/auth.ts`) a `voiceConfig: { voice }` (`gemini/tts/vertex.ts`). Volby `&vregion=eu|global` (výchozí `eu`), `&gmodel=` (výchozí Lite), `&gsplit=`. Answer URL: `mode=brain&tts=vertex&prompt=tts2&gsplit=first&history=text&greet=model&tools=customer`.

TTS samostatně, 10 vět Báry, eu a global střídavě (`tools/cloud-tts/vertex-latency.ts`):

| Model | Region | první zvuk medián / p90 | celek medián / p90 | n |
|---|---|---|---|---|
| 3.8 Lite | eu | 0,32 / 0,38 s | 1,05 / 1,50 s | 30 |
| 3.8 Lite | global | 0,33 / 0,51 s | 1,12 / 1,57 s | 30 |
| 3.8 Flash | eu | 0,56 / 0,60 s | 1,67 / 2,18 s | 20 |
| 3.8 Flash | global | 0,65 / 0,74 s | 1,78 / 2,21 s | 20 |

Vertex je proti Gemini API (Lite 0,53 s, Flash 0,62 s) rychlejší, eu a global se liší v rámci šumu (global má horší p90). V hovoru (první bajt TTS na větu, medián): eu 362 ms (61 vět), global 385 ms (20 vět).

Lokální hovory (`mode=brain`, `prompt=tts2`, `history=text`, Lite, `gsplit=first`), konec řeči → první zvuk Báry:

| Region | hovory | výměn | medián / p90 |
|---|---|---|---|
| eu | short, job, r | 17 | 2,58 / 3,64 s |
| global | jen short | 6 | 2,20 / 3,41 s |
| telefon zakladatele, eu, profil + pozdrav + nástroje customer | 1 | 3 | 2,00 / 2,58 s |

Srovnání s W6g přes Gemini API (Lite, short 2,36–2,91 s, job 1,99–2,65 s): v hovoru téměř stejně, dominuje Realtime text (~0,8 s do první události + věta). Zbývá `global` pro `job` a `r` a `gsplit=sentence`: lokální hovory zastaveny na pokyn (telefonní test zakladatele). Nahrávky `data/local-wav/local-brain-*-vertex-lite-*.m4a`.

Ceník Agent Platform (cloud.google.com/gemini-enterprise-agent-platform/generative-ai/pricing, 13. 11.): 3.8 Lite 0,5 $ text + 6 $/1M audio tokenů do 31. 12. 2026, od 1. 1. 2027 1 + 12 $; 3.8 Flash 0,5 + 9 $, od 2027 1 + 18 $; stejně jako Gemini API a Cloud TTS. Poznámka u cen 2026: „promotional pricing provided through 50% credits back on net spend“, tj. nominální cena je dvojnásobná a polovina se vrací kreditem. Region eu se u TTS jinak neúčtuje (příplatek 1,5× na stránce platí jen pro tuned modely mimo global).

### Po telefonním testu zakladatele (13. 11.): jazyk, styl, loučení, jméno

Zakladatel po dvou hovorech s `tts=vertex`: Bára zněla s ukrajinským nebo slovenským přízvukem. Oprava: `speechConfig.languageCode: "cs-CZ"` se posílá vždy (Agent Platform i Gemini API, `generate.ts`), plus u Agent Platform `speechMetadata.style` „Rodilá česká mluvčí, spisovná čeština s přirozeným českým přízvukem a intonací, klidně a přátelsky do telefonu.“ (`gemini.tts.style`). Styl se nečte nahlas (zvuk jen o ~7 % delší, 0,082 proti 0,077 s/znak, ne o celou větu) a první zvuk nezpomalí (3.8 Lite, 10 vět × 2 kola, střídavě eu/global, `vertex-latency.ts … styl`):

| 3.8 Lite | první zvuk medián / p90 | celek medián / p90 |
|---|---|---|
| eu bez stylu | 0,32 / 0,37 s | 1,09 / 1,39 s |
| eu se stylem | 0,31 / 0,39 s | 1,16 / 1,44 s |
| global bez stylu | 0,32 / 0,41 s | 1,10 / 1,33 s |
| global se stylem | 0,32 / 0,37 s | 1,20 / 1,44 s |

Loučení: `tts2` má doplněk (`farewellBeforeHangup`): při konci Bára nic neohlašuje („hovor ukončím“ nikdy), rozloučí se „Na slyšenou, budeme se těšit.“ a až pak volá `end_call`. `call.ts`: zavěšení čeká na řeč po žádosti, nebo když bylo po žádosti ticho 1,5 s (rozloučení řečené před `end_call`), nejdéle 10 s. Lokálně `short` a `job`: Bára volala `end_call` a hned pak řekla „Na slyšenou, budeme se těšit.“, zavěšeno až po ní (`after_goodbye: true`); varianta rozloučení před nástrojem se v těchto hovorech neobjevila, netestováno.

Případ pro eval: jméno podruhé (hovor `71a5f3e2…`, 12. 11. ~13:25, profil se jménem a otevřenou zakázkou v `callers.json`). Profil v promptu je pod nadpisem „Kdo nejspíš volá (podle čísla)“ s větou, že číslo neověřuje totožnost, a Bára nepozdravila jménem. Po `hold_appointment` se zeptala „Jak se jmenujete?“, volající odpověděl „Super.“ a Bára to vzala jako (nesrozumitelnou) odpověď na jméno: „nerozuměla jsem jménu, zopakujte“. Příčina: nejistota vůči profilu spojená s pravidlem „zeptej se znovu, když jméno zní zkomoleně“ v oddílu Spoken output. Eval: (1) profil zná jméno, Bára se na jméno neptá znovu, jen při nejistotě; (2) odpovědi typu „Super“, „jo“ nejsou jméno. Prompt se kvůli tomu neměnil (rozhodnutí zakladatele).

### Třetí telefonní hovor zakladatele (13. 11.) a předání (kód je neotestovaný, server běží se starým kódem)

Příčina zaseknuté odpovědi (hovor `c3a436aa…`, t≈77 s): po `tool_followup` přišel `response_created` a žádná položka ani delta 21 s, dokud volající neřekl „Haló?“ (OpenAI pak odpověď zrušilo `turn_detected`). Těsně předtím `history=text` nahradila zvukovou položku volajícího textovou (`titem_…`) a přidala výstup nástroje; podezření je na souběh vytvoření odpovědi s touto výměnou položek, nepotvrzeno. Opatření: `stall-guard.ts` (3 s bez položky/delty → `response.cancel` + `response.create`, max 1×, log `response_stalled`).

Hotové v kódu, bez lokálního běhu: `&vad=server|semantic|semantic-low` (`turn-detection.ts`), `stall-guard.ts`, `greeting-guard.ts` (krátké „Dobrý den“ přes pozdrav: řeč do 1,2 s se ignoruje, odpověď serveru se zruší; delší řeč pozdrav přeruší; `interrupt_response:false` jen u `greet=model` s textovým výstupem), jedno rozloučení (`end_call` v odpovědi s textem nepřidá druhou odpověď), číslo volajícího (`callerNumber` → `record_inquiry.phone`, `phone_source: caller_id`), doplněk `tts2` o poptávce a čísle, scénář `pause` v `tools/script.ts` (samples: `node tools/make-samples.ts pause`). Nedokončeno: lokální ověření všeho výše, porovnání `vad` na `pause` a `short`.
