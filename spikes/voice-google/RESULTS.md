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
| W10 | Gemini Live jen text → Azure Vlasta | – | ❌ nestavěno | | | | | | |
| W1g | MAI / gpt-transcribe → Gemini Flash → Vlasta | – | ❌ nestavěno (viz níže) | | | | | | |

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
Registr mozků v s2s (`src/brains/brain.ts`) je uzavřený objekt bez možnosti registrace zvenku; přidat Gemini do režimu `pipeline` bez změny jejich kódu nejde. Vlastní pipeline by zdvojila `pipeline-mode.ts`.

### Test Ř (krok 1)
- Věta „Řemeslník vám to zařídí, potřebujete zaměření příští středu v Přerově.“, 30 hlasů × Live (`gemini-3.8-live`, `-extended-thinking`, `gemini-3.1-flash-live-preview`, `gemini-2.5-flash-native-audio-preview-12-2025`) a TTS (`gemini-3.8-flash-tts` 14 hlasů, `gemini-3.8-flash-lite-tts` 13 hlasů; zbytek zastavil limit Free Tier 10 požadavků denně). Poslech `data/r-test/<model>.m4a`.
- TTS přes Interactions API s anotací `speech_metadata` (styl „mluv česky s rodilou českou výslovností“); pokyn v textu `generateContent` model čte nahlas.
- Extended Thinking na `realtimeInput.text` řekne jen překlenutí („Podívám se na to.“); větu vysloví s `clientContent` „Vyslov přesně: …“.
- Zakladatel po poslechu: Gemini má dobré Ř.
