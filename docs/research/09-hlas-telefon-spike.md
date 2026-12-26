# Hlas do telefonu: výsledky spiku #18 a PoC #1006

Podklady k rozhodnutím v ADR 0034, 0036 a 0041. Měření z 12. až 14. 11. 2026, malé vzorky (1 až 6 hovorů na řádek): čísla jsou orientační.

Zdroje: `spikes/voice-s2s/RESULTS.md`, `spikes/voice-google/RESULTS.md` a `spikes/voice-prompt/results.md` ve větvích `spike/18-s2s` a `spike/18-turns` (do `main` se neslučují). Komentáře: [předání spiku](https://github.com/tomaslachmann/remeslobot-app/issues/18#issuecomment-6825296682), [matice variant](https://github.com/tomaslachmann/remeslobot-app/issues/18#issuecomment-6820723398), [rozbor zaseknutí](https://github.com/tomaslachmann/remeslobot-app/issues/18#issuecomment-6830263507), [rozdělení #120 na story](https://github.com/tomaslachmann/remeslobot-app/issues/120#issuecomment-7170746642), [latence PoC #1006](https://github.com/tomaslachmann/remeslobot-app/issues/1006#issuecomment-6876798892), [kontrola vět v PoC #1006](https://github.com/tomaslachmann/remeslobot-app/issues/1006#issuecomment-6877625806).

„Konec řeči“ je skutečný konec věty volajícího. Lokální měření běží bez telefonu, se syntetickým hlasem volajícího.

## Závěr

- Vítěz spiku je **W6g**: OpenAI Realtime 2.1 slyší volajícího a píše text, Gemini 3.8 Flash Lite TTS (Kore, `cs-CZ`, styl) ho přečte přes Google Cloud Agent Platform. Ověřeno třemi hovory přes Vonage; zakladatel: „tohle zni jako přirozená konverzace“.
- Cena: AI asi 0,032 $/min (od 2027 asi 0,037 $), Vonage 0,0112 $/min. Asi 4,3 až 4,8 $ za 100 minut a 8,6 až 9,6 $ za 200 minut, plus číslo.
- Proof of concept zakladatel 12. 11. uzavřel: „toto bych asi teď ukončil jako proof of concept vydařený celkem“.
- Priorita podle zakladatele: „Následně přesnost údajů a výkyvy latence. Adresa 37 → 307 a „za tři týdny“ → „příští týden“ mají pro použití větší dopad než drobnosti ve formulacích.“

## Tabulka variant (12. 11.)

První zvuk je medián od konce řeči (p90 v závorce). „Jméno, adresa, telefon“ je správnost v argumentech nástrojů.

| Varianta | První zvuk | Ticho po skočení | Porozumění | Nástroje | Výslovnost Ř | $/min |
|---|---|---|---|---|---|---|
| Skládačka MAI přepis → Haiku → Azure Vlasta | 1,97–2,29 s (2,86) | 0,52–0,77 s | komolí jména a telefon | občas špatný nástroj | dobrá | ~0,013 + MAI ~0,009 |
| Skládačka MAI → Sonnet (low) → Vlasta | 2,56–3,12 s | 0,63 s | telefon zkomolený, zeptala se znovu | bez chyby | dobrá | ~0,018 + ~0,009 |
| Skládačka MAI → Luna → Vlasta | 3,64 s (7,12) | 0,50 s | zkomolený telefon zapsala | opakuje věty, jednou sama zavěsila | dobrá | ~0,006 + ~0,009 |
| GPT-Live + Haiku | 1,59 s (překlenutí), obsah 3,17 s | neměřeno | neměřeno | úvahu občas řekne nahlas | špatná | ~0,050 |
| Realtime 2.1 (hlas OpenAI) | 1,3–2,3 s | ~0,18 s | 7/8 jmen, adresa a telefon 8/8 | bez chyby | špatná | ~0,08 |
| Realtime 2.1 mini | 1,4–1,9 s | ~0,18 s | 2/7 jmen | špatné nástroje | špatná | ~0,022 |
| Realtime 2.1 text → Azure Vlasta | 2,0–2,2 s (2,5) | 0,17–0,20 s | 5/6 jmen, adresa a telefon 6/6 | bez chyby | dobrá | ~0,036–0,047 |
| **W6g: Realtime 2.1 text → Gemini TTS** | 2,0–3,3 s podle promptu a modelu hlasu | 0,195 s | jako Realtime 2.1 | všechny nástroje správně | dobrá | OpenAI 0,034–0,042 + TTS 0,005–0,007 |
| Gemini Live 3.8 (mozek i hlas) | 1,60 s (1,92) | 0,17–0,19 s | jméno 2/5, adresa 2/5 (vymýšlí ulici), telefon 3/5 | posunuté dny, sama zavěsila | dobrá | 0,039–0,056 |

Vyřazeno zakladatelem 12. 11.: přepis `gpt-transcribe` („gpt transcribe vyrazujeme“). Azure Vlasta, MAI, Deepgram a Azure přepis se v přijaté cestě nepoužívají.

## Hlas (TTS)

| Hlas | První bajt (medián / p90) | $/min řeči |
|---|---|---|
| Gemini 3.8 Lite přes Agent Platform (`eu`) | 0,32 / 0,38 s | 0,009 (od 2027 0,018) |
| Gemini 3.8 Flash přes Agent Platform (`eu`) | 0,56 / 0,60 s | 0,014 (od 2027 ×2) |
| Gemini 3.8 Lite přes Gemini API | 0,53 / 0,65 s | 0,0091 |
| Azure Vlasta (+15 %) | 0,22 / 0,29 s | 0,0112 |

Regiony `eu` a `global` se v latenci lišily jen v rámci šumu. `speechConfig.languageCode: cs-CZ` a styl „rodilá česká mluvčí“ odstranily přízvuk, který zakladatel slyšel po telefonu, a první zvuk nezpomalily.

## PoC #1006: Realtime volá naše nástroje v backendu (14. 11.)

5 hovorů, 24 výměn, scénáře `short`, `floor`, `job`, `pause`, `barge`.

| Úsek | Medián | p90 |
|---|---|---|
| konec řeči → první zvuk Báry | **2,34 s** | **2,63 s** |
| nástroj tam a zpět (24 volání) | 105 ms | 152 ms |
| z toho čas uvnitř backendu | 44 ms | 72 ms |
| konec řeči → `vad_stop` (ticho VAD 500 ms) | 768 ms | 826 ms |
| `response.created` → první rámec | 1 574 ms | 1 823 ms |
| první bajt Gemini TTS | 350 ms | 394 ms |
| `vad_stop` → hotový přepis | 552 ms | 668 ms |
| `/calls` | 147 ms | 197 ms |
| ticho po skočení do řeči (4×) | 181 ms | 190 ms |

- `response_stalled` 0×.
- Cena 0,051 $/min s mock nástroji, 0,077 $/min s promptem z backendu (ten je delší).
- Backend do prvního zvuku nezasahuje. Cíl ADR 0036 (medián 1,5 s) nesplnila žádná varianta PoC #1006.
- Historie místnosti v instrukcích roste a s ní cena i čas první odpovědi.

## Kontrola vět v PoC (druhé měření 14. 11.)

| | Bez kontroly | Blokující | Optimistická |
|---|---|---|---|
| hovory / výměny | 5 / 24 | 3 / 16 | 3 / 18 |
| konec řeči → první zvuk, medián / p90 | 2,34 / 2,63 s | 3,95 / 4,74 s | 2,28 / 3,11 s |
| posouzených vět | – | 77 | 75 |
| zamítnuto (z toho selhání soudce) | – | 7 (1) | 4 (1) |
| opravných odpovědí | – | 5 | 3 |
| zamítnutá věta mohla zaznít | – | 0 | 2 ze 4 |
| předání hovoru | – | 1 | 0 |
| verdikt soudce, medián / p90 | – | 1,23 / 1,54 s | 1,24 / 1,59 s |

- Z 11 zamítnutí byla 4 správná, 2 nesmyslná, 3 sporná a 2 selhání soudce. Po poslední úpravě instrukcí soudce rozhoduje správně 20 z 20 textových případů; hovory s ní změřené nejsou.
- Blokující režim stojí asi 1,6 s prvního zvuku, tedy zhruba jeden verdikt.
- Výchozí režim a poskytovatele soudce určí #1040.

## Zaseknutá odpověď

Jednou ve 3. hovoru se po volání nástroje 21 s nic nedělo. Rozbor: server OpenAI nezačal počítat (0 vstupních a výstupních tokenů), ztráta paketů to nebyla. Obrana je hlídač, který odpověď zruší a pošle znovu, nová relace a zakrytí ticha frází. V produkci počítat `response_stalled`. Opravena byla i prokázaná chyba: `response.done` chodí pro jedno ID dvakrát (`completed` a `cancelled`), nástroj se proto musí provést nejvýš jednou.

## Případy pro eval

- Telefon volajícího zopakovala jinak, než ho uložila.
- Číslo domu 37 uložila jako 307.
- „Asi za tři týdny“ hledala jako „příští týden“.
- Ptala se na jméno, které profil zná; odpovědi typu „Super“ nebo „jo“ nejsou jméno.
- Cenu správně nechala na řemeslníkovi (pozitivní případ).
- Soudce: „Poptávku jsem předala řemeslníkovi“ po proběhlém nástroji nesmí zamítnout; otázku na volajícího a záměr („teď adresu uložím“) neposuzovat jako tvrzení.
- Soudce: dopočítanou cenu, „přidala jsem termín“ bez nástroje a slib za řemeslníka zamítnout.
- Po opravě nesmí Bára mluvit o svých pravidlech.

## Co spike neověřil

Skákání do řeči s ozvěnou a hlukem na telefonu, falešné spuštění na „Mhm“ (lokálně zastavilo Báru pokaždé, řeší #1016), skutečná cena soudce, region `eu` nebo `global`.
