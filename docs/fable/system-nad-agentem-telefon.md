# Telefon: self-host místo LiveKit Cloud? Rešerše ke K3

> **Varianta 2 se po spiku #18 a 13. 11. 2026 změnila:** telefonii dělá Vonage, mozkem hovoru je OpenAI Realtime ve službě `voice`, věty kontroluje soudce ve `voice`, hlasem je Gemini a skákání do řeči je v pilotu. Platí ADR 0034 (`docs/adr/0034-hlas-ve-trech-castech.md`) a ADR 0036 (`docs/adr/0036-telefon-vola-nas-tah-partaka.md`). LiveKit zůstává zálohou pro případ, že měření prahu 2 s (#2498) dopadne špatně (zakladatel 27. 12. 2026: „Ano, nechat jako zálohu“); nic se nestaví. Text níž je rešerše z 2. 11. 2026 a popisuje stav před tímto rozhodnutím. Zvuk hovoru se neukládá (ADR 0036).

> Rešerše Fable, 2. 11. 2026, k rozhodnutí K3 a K11/N17b v `docs/fable/system-nad-agentem.md` (§2.2 „Telefon (V-B)“, oddíl 11) a k rešerši `docs/fable/system-nad-agentem-reserse.md`, část 3 B. Podnět: zakladatel souhlasí s LiveKit, **pokud to nejde udělat přes VoIP a vlastní službu v Dockeru, klidně v Node.js**. Fakta jsou ověřená z primárních zdrojů 2. 11. 2026 (číslované odkazy v oddílu 7). Co nejde rozhodnout od stolu, je označené **(ověřit ve spiku #18)**. Schváleno zakladatelem 2. 11. 2026; rozhodnutí přijatá v ADR 0041–0043 (změna telefonu v ADR 0034 přijatá 13. a 14. 11. 2026). Návrh §1.3 (invariant odchozí zprávy) je normativní podklad, dokud ho #120 nepřevede do schémat v `packages/contracts`; kontrakt `voice` ↔ Laravel už normují schémata z #1008 v `packages/contracts`.
>
> **Číslování variant:** varianty 1–4 tohoto dokumentu odpovídají K3 v návrhu (11.2) takto: 1 = (c) self-host LiveKit, 2 = (d) Telnyx Media Streaming → služba `voice`, 3 = Pipecat (v návrhu není), 4 = (a) LiveKit Cloud Ship; (b) Cloud Scale s pinningem tu samostatně není.
>
> **Rozhodnutí zakladatele 2. 11. 2026:** pro pilot varianta 2 (Telnyx → služba `voice` v Node), **bez skákání do řeči (barge-in); to přijde v další fázi**. V pilotu Bára svou odpověď vždy dořekne. Co volající řekne, zatímco Bára mluví, se nezahazuje: dokončí se jako další promluva a zpracuje se po dohrání odpovědi. Silero VAD, `clear` a ladění falešných přerušení se v pilotu nedělají; konec promluvy určuje jen endpointing STT. Odstavce o barge-inu níže platí pro další fázi.

---

## 0. Shrnutí

1. **Pro češtinu neexistuje hotový model konce promluvy.** LiveKit turn detector (textový i zvukový v1 a v1-mini) umí 14 jazyků bez češtiny [6]; Pipecat Smart Turn v3.2 umí 23 jazyků bez češtiny (má polštinu, ukrajinštinu, ruštinu) [17]; Deepgram Flux Multilingual 10 jazyků bez češtiny [21]. LiveKit sám pro nepodporovaný jazyk doporučuje režim jen s VAD [7]. Ve **všech** variantách tedy konec promluvy v češtině dělá **endpointing STT** (Deepgram `endpointing` + `utterance_end_ms` [20], Soniox sémantický `<end>` [22]); **Silero VAD** [19] přibude až s barge-inem v další fázi, v pilotu se nepoužívá. Hlavní technická výhoda LiveKitu pro náš případ tím mizí.
2. **Adaptive interruption (chytré skákání do řeči) LiveKitu běží jen jako inference v LiveKit Cloud** [8]; self-hosted worker ji volá s klíči cloudového projektu a po vyčerpání přídělu padá zpět na VAD [8], [9]. Self-host LiveKit s adaptive interruption tedy není „vše v EU“ a bez ní je barge-in stejný VAD jako ve vlastní službě.
3. **Self-host LiveKit SIP potřebuje Redis** („The SIP service and the LiveKit server communicate over Redis“, Redis drží i stav SIP session) a kontejner s host networkingem a veřejnými UDP 5060 + 10000–20000 [1], [2]. To je proti ADR 0035 a tři nové služby (server, SIP, Redis) plus worker.
4. **Telnyx umí obousměrný media streaming přes WebSocket** (`stream_bidirectional_mode: rtp`, kodeky PCMA/PCMU 8 kHz, L16 16 kHz, zprávy `media`, `mark`, `clear`, podepsané spojení Ed25519) [11], přepojení příkazem Call Control `transfer` [12] a EU AnchorSite Frankfurt + `api.telnyx.eu` (směrování do EU, ne smluvní záruka) [13]. Telnyx je v cestě hovoru ve všech variantách (české číslo, ADR 0034), takže varianta bez SFU nepřidává zpracovatele, naopak ubírá LiveKit Inc.
5. **Náš kontrakt je podmnožina toho, co LiveKit Agents řeší.** Tah vrací **celé `reply_customer`** po kontrole (návrh §2.2), žádný stream tokenů do TTS. Nejtěžší část obecného hlasového agenta (přerušení uprostřed streamované generace, zarovnání tokenů s audiem) nepotřebujeme. Zbývá stavový automat poslouchám / přemýšlím / mluvím, endpointing STT, TTS po větách a přehrání s `mark`; VAD barge-in až v další fázi.
6. **Doporučení pro pilot: varianta 2**, tenká hlasová služba `voice` v Node (stejný kód a image jako `apps/gateway`, samostatná služba v docker-compose), Telnyx Call Control + Media Streaming, Deepgram EU (záloha Soniox EU), Azure TTS cs-CZ, vlastní HTTP kontrakt do Laravelu. Odhad ≈ 1 500 řádků TS + ≈ 800 řádků testů, žádný Redis, žádné UDP rozsahy, jen HTTPS. Cena bez LLM ≈ 0,43–0,49 Kč/min, ≈ 150–170 Kč na firmu a měsíc (oddíl 1). **Záloha 1:** self-host LiveKit + agents-js, **záloha 2:** LiveKit Cloud Ship (dosavadní doporučení). Spike #18 má výstupní kritéria, kdy na zálohu přejít (oddíl 5).

---

## 1. Srovnávací tabulka

Objem pro ceny podle odhadu zakladatele (100–200 hovorů do ≈ 2 min na firmu a měsíc): 10 firem × 150 hovorů × 2 min = **3 000 min/měs.** (horní mez 10 × 200 × 2 = 4 000 min), ve špičce jednotky souběžných hovorů. Kurz 21,8 Kč/USD (ČNB 30. 10. 2026, jako návrh). Společné položky všech variant (Deepgram Nova-3 EU 0,0077 + keyterm 0,0013 USD/min ≈ 27 USD, Azure TTS ≈ 0,005 USD/min ≈ 15 USD odhad, 10 českých čísel ≈ 10 USD, odchozí minuty přepojení na mobil) v řádku ceny nejsou. Varianta 2 celkem: 0,0195–0,0227 USD/min ≈ **0,43–0,49 Kč/min**, s číslem ≈ 6,9–7,8 USD ≈ **150–170 Kč na firmu a měsíc** (300 min; při 400 min ≈ 190–220 Kč); výpočet je v návrhu 1.6.

| Kritérium | 1. Self-host LiveKit (server + SIP + Redis + worker) | 2. Telnyx Media Streaming → Node `voice` | 3. Pipecat self-host (Python) | 4. LiveKit Cloud Ship + worker na VPS (dosavadní) |
|---|---|---|---|---|
| České číslo a SIP | Telnyx SIP trunk do vlastního `livekit-sip` | Telnyx Call Control, bez SIP na naší straně | Telnyx Call Control + WebSocket serializer [18] | Telnyx SIP trunk do `<sub>.eu.sip.livekit.cloud` |
| Kde jsou média | Telnyx FRA → náš VPS (EU) | Telnyx FRA → WSS → náš VPS (EU) | jako 2 | Telnyx → LiveKit Cloud (bez pinningu i mimo EU, bez uložení) → VPS |
| Zpracovatelé hlasu | Telnyx, Deepgram, Azure | Telnyx, Deepgram, Azure | Telnyx, Deepgram, Azure | + LiveKit Inc. |
| Konec promluvy v češtině | STT endpointing (Silero až s barge-inem); turn detector cs neumí [6] | STT endpointing (Silero až s barge-inem, vlastní kód) | STT endpointing (Silero až s barge-inem); Smart Turn cs neumí [17] | STT endpointing (Silero až s barge-inem); turn detector cs neumí [6] |
| Barge-in (až v další fázi) | VAD (adaptive jen přes LiveKit Cloud inference [8]) | VAD + `clear` [11] (vlastní kód) | VAD, framework řeší přerušení pipeline | adaptive interruption přes Cloud inference (self-hosted worker platí 1,20 USD/1 000 po přídělu) [8] |
| Přepojení na mobil | odchozí SIP leg přes `livekit-sip` (`createSipParticipant`) nebo SIP REFER [10] | Telnyx `transfer` [12], média dál jen u Telnyxu | vlastní volání Telnyx API | odchozí SIP leg `destination_country` fr/de |
| Nové služby v compose | 4: `livekit`, `livekit-sip`, `redis`, `agent` | 1: `voice` (image gateway) | 1: `pipecat` (Python) | 1: `agent` |
| Otevřené porty | UDP 5060, UDP 10000–20000, host networking [1] | jen 443 (Caddy, WSS + webhook) | jen 443 | jen odchozí |
| Redis vs ADR 0035 | **porušuje** (Redis nutný pro SIP [1]) | v souladu | v souladu | v souladu |
| Vlastní kód hlasové vrstvy | ≈ 400–600 řádků + konfigurace SFU/SIP/trunků | ≈ 1 500 + testy | ≈ 400–600 Python | ≈ 400–600 |
| Jazyk | Node (agents-js 1.9.5) nebo Python (1.8.10) [4], [5] | Node (TS) jako gateway | Python | Node nebo Python |
| Platforma navíc / měs. | 0 USD + větší VPS; Telnyx SIP ≈ 0,0032 USD/min ≈ 10 USD | Telnyx Voice API 0,002 + media streaming 0,0035 USD/min [15] (+ případný poplatek za příchozí hovor (SIP) ≈ 0,0032 USD/min, ověří #18) ≈ 17–26 USD | jako 2 | 50 USD Ship (SIP minuty pod 5 000 v ceně) + Telnyx SIP ≈ 10 USD + adaptive interruption 0–24 USD |
| Vendor lock-in | žádný (Apache 2.0) | Telnyx protokol streamu; Twilio má téměř stejný (`media`, `mark`, `clear`) [16] | Pipecat (BSD) | LiveKit Cloud (worker přenositelný na 1) |
| Hlavní riziko | provoz 4 služeb, Redis, UDP, RTP bez šifrování (SRTP ověřit) | vlastní realtime kód a ladění | další jazyk v repu | tranzit médií mimo EU, další zpracovatel |

Rozdíly v ceně jsou nejvýš desítky USD měsíčně za pilot (do ≈ 150 Kč na firmu); **cena nerozhoduje**. Rozhoduje provoz, EU a kolik vlastního realtime kódu unese jeden vývojář s agenty.

---

## 2. Zjištění po variantách

### 2.1 Varianta 1: self-host LiveKit v docker-compose

- **Služby:** `livekit-server` (Apache 2.0, v1.13.11 z 25. 10. 2026) [25], `livekit-sip` (Apache 2.0, tagy do v1.22.0) [1], **Redis** a agent worker.
- **Redis je pro SIP nutný i na jednom stroji.** README `livekit/sip`: SIP a server komunikují přes Redis a Redis je úložiště stavu SIP session; v konfiguraci je `redis` mezi povinnými poli [1]. Samotný `livekit-server` Redis na jednom uzlu nepotřebuje („recommended for production deploys“) [3], ale se SIP ano. Redis by byl jen interní sběrnice LiveKitu, aplikace by ho nepoužívala; i tak jde o výjimku z ADR 0035.
- **Síť:** „The container must be run with host networking enabled … this large range of ports is hard for docker to handle“ [1]; veřejně UDP 5060 a 10000–20000 [2]. Pro čistě telefonní provoz nemusí být `livekit-server` veřejný (worker běží na témže stroji, žádný prohlížeč), takže odpadá TLS certifikát a TURN [3]. Lokální vývoj na macOS s host networkingem je slabé místo.
- **Šifrování:** Telnyx → `livekit-sip` je SIP/RTP; zda self-hosted `livekit-sip` umí TLS + SRTP, jsem v README nenašel **(ověřit ve spiku #18, jen pokud se na variantu 1 přejde)**. Varianta 2 má média přes WSS šifrovaná vždy.
- **Agents JS (`@livekit/agents` 1.9.5, 28. 10. 2026)** [4], [24] je zralý: `llmNode`, `onUserTurnCompleted`, `preemptiveGeneration`, pluginy `silero`, `deepgram` (STT i TTS), `soniox` (STT i TTS), `livekit` (turn detector), `azure` **jen STT** (v `plugins/azure/src` je jen `stt.ts`) [4]. Python (`livekit-agents` 1.8.10, 29. 10. 2026) má Azure TTS, Speechmatics, AWS, Telnyx plugin a některé volby jen pro Python (`local_fallback`, `backchannel_boundary`) [5], [6], [8]. **Azure TTS v Node = vlastní třída TTS (≈ 150 řádků) nad `microsoft-cognitiveservices-speech-sdk` 1.53.0** [24].
- **Turn detection:** zvukový detektor v1 běží přes LiveKit Inference, v1-mini lokálně na CPU, oba 14 jazyků bez češtiny; co dělá s nezmapovaným jazykem, dokumentace neříká („Unmapped languages keep the calibrated default“) [6]. Textový detektor je deprecated a zmizí v 2.0 [6].
- **Přepojení:** Node `livekit-server-sdk` má `SipClient.createSipParticipant` i `transferSipParticipant` [10]. REFER přes Telnyx má na fóru LiveKit hlášené 603 Decline (nutná hlavička Diversion, [12]); odchozí leg drží média hovoru s řemeslníkem na našem VPS.

### 2.2 Varianta 2: Telnyx Media Streaming → Node služba `voice`

**Jak to funguje (vše z [11], [12], [13]):**

1. Příchozí hovor na české číslo → webhook `call.initiated` (Call Control aplikace s AnchorSite Frankfurt, API `api.telnyx.eu`) → `voice` zavolá `answer` se `stream_url=wss://…/telnyx/media`, `stream_track=inbound_track`, `stream_bidirectional_mode=rtp`, `stream_bidirectional_codec=PCMA` (nebo `L16` 16 kHz).
2. Telnyx otevře WSS (podpis `telnyx-signature-ed25519` + `telnyx-timestamp`), pošle `start` s `media_format`, pak `media` s base64 a číslem `chunk` (může přijít mimo pořadí, řadit podle `chunk`).
3. Audio do Deepgram live (`api.eu.deepgram.com`, `endpointing`, `utterance_end_ms` ≥ 1000, `interim_results`) a v další fázi (barge-in) souběžně do Silero VAD (ONNX, 8/16 kHz, < 1 ms na 30ms chunk na jednom vlákně [19], `onnxruntime-node` 1.31.1 [24]); v pilotu se VAD nepoužívá.
4. Konec promluvy = `speech_final` nebo `UtteranceEnd` bez předchozího `speech_final` (postup doporučený Deepgramem [20]); u Soniox token `<end>` s `max_endpoint_delay_ms` 500–3000 [22].
5. Po konci promluvy: pokud tah do ≈ 300 ms neodpoví, přehraje se **předsyntetizovaná přemosťovací fráze z cache** (audio v PCMA leží v paměti, zazní do 0,1 s). Tím je mechanismus fráze z §2.2 deterministický a měřitelný, bez kandidátů `llm_node` / `session.say` / `BackgroundAudioPlayer`.
6. Tah vrátí celé `reply_customer` → Azure TTS (`germanywestcentral`) v **`raw-8khz-8bit-mono-alaw`** [23], tedy přímo kodek hovoru bez překódování → zprávy `media` po 20 ms → za každou větu `mark`. Návrat `mark` = věta dohrála (ekvivalent `wait_for_playout()`).
7. **Barge-in (až v další fázi, v pilotu ne):** v pilotu `voice` během mluvení Báry nic nepřerušuje; přepis běží dál a promluva, která skončí během odpovědi, se pošle jako další tah po posledním `mark`. V další fázi: když VAD během mluvení hlásí řeč déle než práh (start 250–400 ms) a STT vrátí aspoň dvě slova, `voice` pošle `clear` (zahodí frontu přehrávání [11]), zruší TTS a nahlásí Laravelu, kam až se odpověď dohrála (poslední vrácený `mark`). Práh je jazykově nezávislý, žádné seznamy českých citoslovcí (pravidlo „žádný parser češtiny“).
8. **Control:** `transfer_to_tradesman` → `POST /v2/calls/{id}/actions/transfer` s `to` = mobil řemeslníka, `timeout_secs`, `command_id` pro idempotenci [12]; `hang_up` → `hangup`; `take_message` → vzkaz zapsal Laravel v témže tahu, `voice` dohraje a zavěsí. Po přepojení zůstávají média jen u Telnyxu, hovor zákazníka s řemeslníkem neposloucháme ani nepřepisujeme.

**Kolik kódu (odhad, TypeScript):** webhook + Call Control klient + ověření podpisu ≈ 200; WS server médií (pořadí, kodek, `mark`/`clear`, tempo odesílání) ≈ 250; `StreamingTranscriber` s adaptéry Deepgram a Soniox (vlastní ho N18, gateway diktátu N6 ho převezme) ≈ 150; Silero přes `onnxruntime-node` ≈ 120 (až s barge-inem); stavový automat hovoru (poslouchám / přemýšlím / mluvím, endpoint, fráze, ticho → dotaz → zavěšení, limit délky; v další fázi barge-in a falešné přerušení) ≈ 400, v pilotu méně; Azure TTS adaptér + cache frází ≈ 150; klient Laravelu ≈ 150; metriky ≈ 100. **≈ 1 500 řádků + ≈ 800 řádků testů** (v pilotu bez barge-inu o něco méně) (simulátor Telnyx WS přehrávající nahrané hovory, jednotkové testy automatu). Pro agenty dobře rozdělitelné, protože každá část má úzké rozhraní.

**Rizika:**
- **Ladění, ne objem kódu.** Prahy endpointingu a barge-inu na reálných českých hovorech (pauzy při diktování adresy, „ehm“, hluk stavby, hlasitý odposlech) jsou práce na týdny poslechu. Totéž ale čeká každou variantu, protože model konce promluvy pro češtinu nikde není (bod 0.1).
- **Předčasný konec promluvy:** když zákazník pokračuje dřív, než Bára začne mluvit (tah ještě běží), `voice` počká na odpověď běžícího tahu, zahodí ji a pošle spojenou promluvu s `replaces_seq`; Laravel tah označí jako „nevyslovený“ (platí i pro LiveKit, kde to dělá framework; u nás je to explicitní pole kontraktu, oddíl 3).
- **Tempo odesílání a přesnost `mark`:** jestli Telnyx v režimu `rtp` bufferuje audio poslané rychleji než real-time a jak přesně vrací `mark` **(ověřit ve spiku #18)**. Limit „jednou za sekundu“ je v dokumentaci u MP3 režimu [11].
- **EU není smluvně garantované:** AnchorSite a `api.telnyx.eu` směrují do EU „under normal conditions“, při výpadku jinam; „Processing location is not contractually guaranteed“ [13]. Odkud se připojuje WSS media streamu, dokumentace neuvádí **(ověřit ve spiku #18: zdrojová IP a RTT z Frankfurtu)**. Stejné riziko nese Telnyx ve všech variantách.
- **Jedna služba drží všechny hovory:** pád `voice` ukončí probíhající hovory. Proto samostatná služba v compose (ne uvnitř procesu gateway, kde by pád chatu výlohy shodil i telefon) a restart policy; při 3 000–4 000 min/měs. jsou souběžné hovory v jednotkách.

### 2.3 Varianta 3: Pipecat self-host (stručně)

Pipecat 1.15.0 (29. 10. 2026) má `TelnyxFrameSerializer` (PCMU/PCMA 8 kHz, automatické zavěšení přes REST, přepojení ne) [18], služby Azure TTS a STT, Deepgram, Soniox a Silero VAD; pipeline řeší přerušení za nás. Smart Turn v3.2 (BSD-2, ONNX, 8 MB, < 100 ms na CPU) češtinu nemá, ale je otevřený včetně dat a trénovacích skriptů, takže doladění na české nahrávky je možné [17]. Architektonicky je to varianta 2 v Pythonu s hotovým frameworkem: méně vlastního kódu (≈ 400–600 řádků), ale třetí jazyk v repu (PHP, TS, Python) a STT adaptéry nesdílené s gateway diktátu. Dává smysl jen tehdy, kdyby vlastní automat ve variantě 2 ve spiku nefungoval a zakladatel nechtěl LiveKit.

### 2.4 Varianta 4: LiveKit Cloud Ship (základní linie z návrhu)

Ověřeno v návrhu (K3) 2. 11. 2026, znovu neověřuji: 50 USD/měs., EU datový region, EU SIP endpoint, pinning médií až od Scale (500 USD/měs.), tranzit médií mimo EU bez uložení, DPA + DPF/SCC, worker na EU VPS platí WebRTC a SIP minuty. **Nové k této variantě:** (a) poplatek za turn detection (0,50 USD/1 000) by se platil za model bez češtiny [6], takže položka v K3 je bezpředmětná; (b) jediná skutečná výhoda pro češtinu je adaptive interruption, kterou dokumentace popisuje jako „meant to be used with any spoken language“ [8]; pro self-hosted worker se platí po přídělu, podle fóra je v každém plánu 40 000 požadavků měsíčně [9] (fórum, ne dokumentace).

---

## 3. Napojení na Laravel tah

Ve všech variantách volá hlasová vrstva **náš vlastní HTTP kontrakt, ne OpenAI-kompatibilní SSE.** Tah vrací celé `reply_customer` po kontrole, takže streamování nic nepřináší, a navržená změna ADR 0034 (d) se SSE z PHP vyhýbá i u diktátu. OpenAI-kompatibilní adaptér by byl potřeba jen pro hostované zálohy (Telnyx AI Assistants, ElevenLabs Agents) a do pilotu se nestaví.

Kontrakt (`/internal/phone/calls`, `/turns`, `/end`; HMAC, idempotence, nejvýš jeden tah v letu na hovor, `replaces_seq`, záloha `voice` při nedostupném Laravelu) je normativně popsaný jen v návrhu §2.2 („Kontrakt `voice` ↔ Laravel“); vlastní ho N18, stranu Laravelu implementuje #45.

Kontrakt je stejný pro varianty 1, 2 i 4: v LiveKitu by ho volal vlastní `llmNode`, ve variantě 2 přímo stavový automat. **Přechod mezi variantami tedy mění jen hlasovou vrstvu, ne Laravel.**

---

## 4. Doporučení

### Pilot (1. 4. 2027)

**Varianta 2: služba `voice` v Node, Telnyx Call Control + Media Streaming, Deepgram EU / Soniox EU, Azure TTS cs-CZ.** Důvody:

1. **Splňuje podmínku zakladatele:** jde to přes VoIP providera a jednu službu v Dockeru v Node.js, takže LiveKit není potřeba.
2. **Výhody LiveKitu pro češtinu odpadají:** turn detector češtinu neumí (ani Smart Turn, ani Flux) a adaptive interruption je jen cloudová inference. Self-host LiveKit by nám dal stejný VAD a STT endpointing jako vlastní služba, jen se čtyřmi službami a Redisem navíc.
3. **Provoz a ADR 0035:** žádný Redis, žádné UDP rozsahy, žádný host networking, jen HTTPS přes Caddy, který N17b stejně staví. Gateway už je druhý proces podle ADR 0035; `voice` je jen druhá služba z téhož image.
4. **Znovupoužití:** STT adaptéry (`StreamingTranscriber`, Deepgram a Soniox) staví N18 pro telefon a gateway diktátu (N6) je druhý konzument. Jeden kód pro přepis, jedny metriky WER.
5. **EU a zpracovatelé:** Telnyx (FRA) → náš VPS (EU) → Deepgram EU, Azure EU. LiveKit Inc. vypadá ze seznamu zpracovatelů a odpadá tranzit médií mimo EU z K3 (a).
6. **Náš kontrakt je jednoduchý:** celé `reply_customer`, žádný stream tokenů. Stavový automat je malý a deterministický, přesně ten druh kódu, který podle „systému nad agentem“ má být v kódu.

**Zálohy v pořadí** (latence nad cíl se nejdřív řeší kratšími odpověďmi a nastavením modelu, návrh §2.2, teprve pak zálohami): (1) self-host LiveKit + agents-js (Node), pokud by vlastní automat nešel odladit; stejný Telnyx a stejný kontrakt, cena = Redis výjimka z ADR 0035; (2) LiveKit Cloud Ship s adaptive interruption, až v další fázi a jen pokud by barge-in na VAD byl v praxi nepoužitelný (falešná přerušení) a self-host nepomohl; (3) Telnyx AI Assistants s custom LLM (z návrhu) jako nouzová.

### Launch

Ponechat variantu 2, pokud pilot splní cíle (oddíl 5). Investovat do kvality konce promluvy, ne do platformy: (a) vyhodnotit Smart Turn v3.2 přes `onnxruntime-node` na českých nahrávkách z pilotu a případně ho doladit na nich (otevřený model i data [17]; zvuk hovorů se neukládá, takže jen nahrávky od testerů se souhlasem a podle retence); (b) sledovat, zda LiveKit, Deepgram Flux nebo Soniox přidají češtinu do modelu konce promluvy. Pokud by Telnyx nesplnil EU požadavky právníka, záměna za Twilio Media Streams je adaptér ≈ 100 řádků (μ-law 8 kHz, `mark`, `clear`, region IE1 [16]), ale Twilio neumí hlas i SMS na jednom českém čísle (ADR 0034).

---

## 5. Co ověří spike #18 (upravené zadání pro variantu 2)

Topologie: Telnyx české číslo (AnchorSite Frankfurt, `api.telnyx.eu`, Data Locality Německo) → prototyp `voice` na dočasném EU VPS (spike na N17b nečeká, aby výsledek byl k rozhodnutí K11 včas; N18 na prototyp navazuje) → Laravel na témže VPS. **(ověřit ve spiku #18):**

1. **Latence** medián a p90 od konce promluvy (poslední slovo podle STT časování) do prvního vzorku odpovědi u volajícího; cíl 1,5 s, fráze do 0,5 s. Rozpad: endpoint, tah, TTS první bajt, odeslání do Telnyxu.
2. **Endpointing v češtině:** Deepgram `endpointing` 300 / 500 / 800 ms + `utterance_end_ms` 1000 vs. Soniox `<end>` s `max_endpoint_delay_ms` a `endpoint_latency_adjustment_level`; podíl utnutých promluv na ≥ 20 hovorech s pauzami (adresa, čísla, „ehm“). Jestli Soniox sémantický endpointing funguje pro češtinu, dokumentace neříká [22].
3. **Mluvení přes Báru (pilot bez barge-inu):** jak často volající mluví, zatímco Bára mluví, a jestli zpracování té promluvy po dohrání odpovědi působí přirozeně; z toho vyjde priorita barge-inu pro další fázi. **Ozvěna z hlasitého odposlechu:** jak často STT přepíše Bářina slova jako promluvu volajícího (bez barge-inu z toho vznikne falešný tah). Měření barge-inu se ve spiku #18 nedělá (další fáze); až s ním: práh VAD a minimum slov; falešná přerušení na „mhm“, „jo“, hluku a hlasitém odposlechu; doba od začátku řeči volajícího po ztišení (`clear`).
4. **Telnyx streaming:** kodek PCMA vs. L16 (kvalita STT, žádné překódování), tempo odesílání a bufferování v režimu `rtp`, přesnost `mark`, zdroj a RTT WSS spojení (je ve Frankfurtu?).
5. **Přepojení:** jaké číslo uvidí řemeslník (sémantika `from` u `transfer` se ve zdrojích liší [12]; české pravidlo pro zobrazení cizího čísla ověřit u Telnyxu), co se stane, když řemeslník nezvedne (vrátí se hovor k Báře?), a **smyčka přesměrování** (nezvednutý mobil řemeslníka přesměruje operátor zpět na číslo Báry; platí pro `transfer_to_tradesman` i zálohu při výpadku Laravelu) a **hlasová schránka mobilu**: přepojení nesmí skončit v hlasové schránce řemeslníka (zjistit, zda `transfer` umí detekci záznamníku nebo zda je nutný `dial` + `bridge`). Platí pro všechny varianty.
6. **Cena:** skutečné sazby Telnyxu pro CZ (Voice API, příchozí poplatek, media streaming, odchozí na český mobil) z faktury za spike; veřejný ceník českou sazbu nezobrazuje [15].
7. **Česká čísla:** registrace u Telnyxu (osoba v ČR při nákupu, firma: výpis z rejstříku, adresa v obvodu předvolby a doklad adresy ne starší 3 měsíců [14]), doba schválení; hlas i SMS na témže čísle (spike z ADR 0034).
8. **Výstupní kritéria pro přechod na zálohu:** hlasová vrstva sama (bez tahu) přidává mediánově > 600 ms, nebo podíl utnutých promluv (endpointing) > 1 z 10 hovorů po ladění, nebo kód `voice` přeroste 3 000 řádků bez testů. Pak spike zkusí zálohu 1 se stejným kontraktem.

Body o LiveKitu (EU SIP endpoint, pinning, cena turn detection a adaptive interruption) se přesouvají jen do záloh.

---

## 6. Co by se změnilo v návrhu a ADR

- **K3:** přidat variantu **(d) bez SFU: Telnyx Call Control + Media Streaming → služba `voice` (Node) na EU VPS** jako doporučenou pro pilot; (a) Cloud Ship a (c) self-host LiveKit zůstávají jako zálohy, (b) Scale odpadá jako cíl launche. Opravit: turn detection LiveKitu češtinu neumí (položka 0,50 USD/1 000 je bezpředmětná); adaptive interruption je jen cloudová inference; self-host SIP vyžaduje Redis a host networking. Přepojení = Telnyx `transfer`, ne odchozí SIP leg s `destination_country`; riziko „hovor mimo EU při výpadku regionu“ zůstává jen na straně Telnyxu (failover AnchorSite).
- **§2.2 Telefon (V-B):** mechanismus přemosťovací fráze je předsyntetizované audio z cache, přehrané stavovým automatem `voice` po ≈ 300 ms bez odpovědi; `wait_for_playout()` = návrat `mark` od Telnyxu. Kontrakt tahu = vlastní HTTP podle návrhu §2.2 (v pilotu `replaces_seq`, pole `interrupted` až s barge-inem).
- **K11 / N17b:** z N17b vypadá „LiveKit agent worker (Python)“ a parametr K3; místo toho služba `voice` z image gateway pod restart policy, route v Caddy pro `wss://…/telnyx/media` a webhook Call Control, metriky na hovor (latence po částech, utnuté promluvy, mluvení přes Báru) a alarm na selhání tahu během hovoru. Žádný Redis, žádné UDP porty ve firewallu. N17b už nemusí být parametrický.
- **N17a:** beze změny. **N18:** `StreamingTranscriber` (8 kHz PCMA vstup, události konce promluvy; rozhraní v návrhu §3.1) vlastní N18 a **N6** ho převezme pro diktát. **#45:** „minuty z platformy“ → minuty z `voice` (`/end`).
- **ADR 0034:** část (b) se mění z „hotová hlasová platforma“ na **„tenká vlastní hlasová vrstva v Node nad Telnyx Call Control a Media Streaming, STT a TTS jako vyměnitelné adaptéry“**. Je to obrat proti 0034 („přepis, syntéza a řízení hovoru v reálném čase nestavíme“), proto nová verze ADR s odůvodněním: pro češtinu žádná platforma nemá model konce promluvy, EU bez Enterprise smluv, ADR 0035, sdílení přepisu s diktátem. Přijme se až po spiku #18. Zálohy (self-host LiveKit, LiveKit Cloud) jako Considered Options.
- **ADR 0035:** pro variantu 2 beze změny významu; jen doplnit, že gateway image běží jako dvě služby (WebSockety aplikace a výlohy, telefon). Varianta 1 by vyžadovala výslovnou výjimku „Redis jen jako interní sběrnice LiveKitu, aplikace ho nepoužívá“.
- **ADR 0036:** beze změny principu (tah je model, platforma je ucho a ústa); upřesnit, že kontrakt je vlastní HTTP a celé `reply_customer`, ne streamovaný OpenAI endpoint.

---

## 7. Zdroje (ověřeno 2. 11. 2026)

1. LiveKit SIP, README a konfigurace (Redis povinný, porty, host networking, Apache 2.0): https://github.com/livekit/sip
2. LiveKit docs, Self-hosting SIP server (porty 5060 a 10000–20000 z internetu): https://docs.livekit.io/home/self-hosting/sip-server/
3. LiveKit docs, Self-hosting deployment (Redis „recommended for production“, TLS, TURN): https://docs.livekit.io/home/self-hosting/deployment/
4. LiveKit Agents JS, README a adresář `plugins/` (`azure` jen `stt.ts`), release `@livekit/agents@1.9.5` z 28. 10. 2026: https://github.com/livekit/agents-js
5. LiveKit Agents Python, adresář `livekit-plugins/` (Azure TTS), release 1.8.10 z 29. 10. 2026: https://github.com/livekit/agents
6. LiveKit docs, Turn detector (14 jazyků bez češtiny, v1 přes Inference, v1-mini lokálně, Node API, textový detektor deprecated): https://docs.livekit.io/agents/build/turns/turn-detector/
7. LiveKit docs, Turns overview (režim VAD pro nepodporovaný jazyk, barge-in z VAD/STT): https://docs.livekit.io/agents/build/turns/
8. LiveKit docs, Adaptive interruption handling (inference v LiveKit Cloud, Node ≥ 1.2.0, pád na VAD): https://docs.livekit.io/agents/logic/turns/adaptive-interruption-handling
9. LiveKit Community (fórum, neoficiální): https://community.livekit.io/t/adaptive-interruption-for-self-hosted/625 a https://community.livekit.io/t/roadmap-for-adaptive-interruption-handling-in-self-hosted-livekit-workers/1172
10. LiveKit Node server SDK, `SipClient.ts` (`createSipParticipant`, `transferSipParticipant`): https://github.com/livekit/node-sdks/blob/main/packages/livekit-server-sdk/src/SipClient.ts
11. Telnyx, Media Streaming over WebSockets: https://developers.telnyx.com/docs/voice/programmable-voice/media-streaming
12. Telnyx, Transfer call (Call Control) a External transfers (SIP REFER, Diversion): https://developers.telnyx.com/api-reference/call-commands/transfer-call, https://developers.telnyx.com/docs/voice/sip-trunking/features/external-transfers
13. Telnyx, Regional endpoints a Voice API services in Europe (AnchorSite, `api.telnyx.eu`, Data Locality, failover): https://developers.telnyx.com/docs/account-setup/regional-endpoints, https://developers.telnyx.com/docs/voice/programmable-voice/voice-api-services-in-europe
14. Telnyx Support, Czech Republic DID requirements: https://support.telnyx.com/en/articles/5464141-czech-republic-did-requirements
15. Telnyx, ceník Call Control (Voice API 0,002 USD/min, Media Streaming 0,0035 USD/min, číslo 1 USD/měs.; česká sazba nezobrazena): https://telnyx.com/pricing/call-control
16. Twilio, Media Streams a WebSocket messages (μ-law 8 kHz, `clear`, `mark`, region IE1): https://www.twilio.com/docs/voice/media-streams, https://www.twilio.com/docs/voice/media-streams/websocket-messages
17. Pipecat Smart Turn v3.2 (23 jazyků bez češtiny, BSD-2, ONNX `inference.py`): https://github.com/pipecat-ai/smart-turn
18. Pipecat, Telnyx serializer; release v1.15.0 z 29. 10. 2026: https://docs.pipecat.ai/server/services/serializers/telnyx, https://github.com/pipecat-ai/pipecat
19. Silero VAD (MIT, 8/16 kHz, < 1 ms na chunk, ONNX): https://github.com/snakers4/silero-vad
20. Deepgram, End of speech detection (`endpointing`, `utterance_end_ms`, `speech_final`): https://developers.deepgram.com/docs/understanding-end-of-speech-detection
21. Deepgram Flux Multilingual (10 jazyků bez češtiny): https://deepgram.com/blog/introducing-flux-multilingual, https://www.speechtechmag.com/Articles/News/Speech-Technology-News/Deepgram-Launches-Flux-Multilingual-174630.aspx
22. Soniox, Endpoint detection (sémantický endpointing, parametry): https://docs.soniox.com/stt/rt/endpoint-detection
23. Microsoft Learn, Text to speech REST API, Audio outputs (`raw-8khz-8bit-mono-alaw`, `raw-16khz-16bit-mono-pcm`): https://learn.microsoft.com/en-us/azure/ai-services/speech-service/rest-text-to-speech
24. npm registry (`npm view`, 2. 11. 2026): `@livekit/agents` 1.9.5, `onnxruntime-node` 1.31.1, `microsoft-cognitiveservices-speech-sdk` 1.53.0, `telnyx` 7.29.0
25. LiveKit server, README (Apache 2.0) a release v1.13.11 z 25. 10. 2026: https://github.com/livekit/livekit
