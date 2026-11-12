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
