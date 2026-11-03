# Remeslobot: cena pilotu a minuty hlasu

> 31. 10. 2026. Podklad k vizi v4: sekce 9 „Cena je experiment“, 13 „Telefon“ a otevřená otázka 15.4. Vizi tento dokument nemění.
> Ceny jsem ověřoval 31. 10. 2026 na stránkách poskytovatelů. **[P]** znamená ověřeno v primárním zdroji (ceník, dokumentace nebo strojově čitelný ceník výrobce). **[S]** je sekundární zdroj. **[odhad]** je můj předpoklad bez zdroje.
> Kurz ČNB platný 30. 10. 2026: **1 USD = 21,814 Kč, 1 EUR = 24,360 Kč** [P, cnb.cz]. Všechny ceny jsou **bez DPH**, pokud není uvedeno jinak.

---

## 1. Shrnutí

- **Telefon je jediná položka, na které záleží.** Všechno ostatní dohromady (LLM pro výlohu, vlákno, Hlídače a paměť, přepis diktátu, pošta, úložiště) stojí 8–30 Kč na řemeslníka a měsíc. Hlasový agent na telefonu stojí **0,65 Kč/min** na vlastním stacku a **1,4–2,2 Kč/min** na hotové platformě. Vize v sekci 13 odhadovala 1–3 Kč/min. Druhý nejdražší náklad jsou **SMS potvrzení volajícímu** (3 Kč za SMS přes Telnyx).
- **Náklad na řemeslníka měsíčně** (počítáno s pilotní platformou, v závorce vlastní stack):
  - málo telefonuje (10 hovorů): **100 Kč** (74 Kč),
  - středně (30 hovorů): **250 Kč** (152 Kč),
  - hodně (60 hovorů): **517 Kč** (283 Kč).
- **Doporučení pro pilot:**
  - jeden tarif se **100 minutami** hlasu,
  - nad limit **4 Kč za minutu** se stropem, který si řemeslník nastaví (výchozí 200 Kč),
  - tři testované cenové body **390 / 690 / 990 Kč** měsíčně bez DPH,
  - **690 Kč** považuji za cílovou cenu.
- **Marže při 690 Kč:** 61 % u středního profilu na pilotní platformě, 75 % na vlastním stacku. Nejhorší případ je řemeslník, který hodně telefonuje a platí 390 Kč na pilotní platformě: marže 24 %, ale pořád kladná, protože nad limit doplácí.
- **Co z toho plyne:**
  - **Cena 390 Kč je udržitelná jen s vlastním hlasovým stackem.** Pokud v pilotu vyhraje, je třeba vlastní stack postavit před škálováním, nebo snížit minuty v tarifu na 60.
  - **SMS posílat jen při rezervaci a přes levnější bránu.** Plán počítá s potvrzením zhruba každého druhého hovoru, tedy v průměru 1,5 Kč za hovor.

---

## 2. Model nákladů: jednotkové ceny

### 2.1 Telefonie (číslo, minuty, stream, nahrávání, SMS)

Řemeslník si přesměruje nepřijaté hovory ze svého mobilu na naše VoIP číslo. Přesměrovaný úsek platí řemeslník svému operátorovi podle svého tarifu (vize, sekce 13). Pro nás je to příchozí hovor na české číslo.

| Položka | Telnyx | Twilio | Zdroj |
|---|---|---|---|
| Číslo národní (+420 910) / měs. | 0,60 $ | 1,50 $ | [P] telnyx.com/pricing.md; Twilio SiteNumbersPricing.csv |
| Číslo mobilní (+420 73x) / měs. | 0,60 $ | 12,00 $ (**jen SMS, bez hlasu**) | [P] tamtéž |
| Číslo geografické / měs. | 1,00 $ | neprodává | [P] tamtéž |
| Příchozí minuta (národní/mobilní číslo) | 0,0024 $ | 0,0107 $ | [P] tamtéž |
| Poplatek platformy (Voice API) | 0,002 $/min | v ceně | [P] telnyx.com/pricing.md |
| Media stream (websocket pro AI) | 0,0035 $/min | 0,0044 $/min | [P] telnyx.com/pricing.md; twilio.com/en-us/voice/pricing/cz |
| Nahrávání hovoru | 0,002 $/min, úložiště do 10 000 min zdarma | 0,0025 $/min + 0,0005 $/min měsíčně | [P] tamtéž |
| Příchozí SMS (ČR) | **0 $** | 0,0075 $ | [P] tamtéž; twilio.com/en-us/sms/pricing/cz |
| Odchozí SMS (ČR) | 0,1375 $ (**3,00 Kč**) | 0,0706 $ (1,54 Kč) | [P] tamtéž |

**Telnyx, telefonie za minutu (vlastní agent přes websocket): 0,0024 + 0,002 + 0,0035 + 0,002 (nahrávání) = 0,0099 $ = 0,22 Kč.**

Na čem volba stojí:

- **Twilio neumí hlas a SMS na jednom českém čísle.** Mobilní čísla mají jen SMS, národní jen hlas [P, CSV]. Pro výlohu („pošli SMS na stejné číslo“) by byla potřeba dvě čísla a mobilní stojí 12 $ měsíčně.
- **Telnyx** je za minutu zhruba poloviční a příchozí SMS má zdarma. Obousměrné SMS uvádí u lokálních čísel [P]. **Zda je umí i mobilní nebo národní číslo, je neověřené** (vyhledávání čísel je za přihlášením). To je úkol pro spike VoIP ve fázi 0.
- **Regulace u Telnyxu** [P, support.telnyx.com, článek 5464141]:
  - doklad totožnosti z EU,
  - u firmy výpis z českého obchodního rejstříku,
  - doklad adresy ne starší 3 měsíců,
  - u geografického čísla adresa v dané oblasti,
  - podmínka „fyzicky v zemi při nákupu“.
  - **Pro jedno číslo na řemeslníka:** čísla kupuje Remeslobot na sebe, ne řemeslník, a je potřeba ověřit, zda to podmínky dovolují *(ověřit ve spiku)*.
- **Odchozí SMS jsou drahé.** České SMS brány stojí podle mého odhadu kolem 1 Kč za SMS **[odhad, neověřeno]**. Posílat potvrzení přes bránu se Sender ID místo přes Telnyx číslo ušetří 2 Kč za SMS. Sender ID u T-Mobile a O2 vyžaduje registraci (vize, sekce 13).
- Alternativa z EU: **Zadarma**, geografické číslo za 3,20 € měsíčně a příchozí hovory zdarma [P]. Má ale jen SIP bez websocket streamu a SMS jsem tam nenašel. Pro pilot nevhodná.

### 2.2 Hlasový agent: přepis, model, syntéza za minutu

Předpoklad: parťák mluví asi **50 % hovoru**. Při **~850 znacích za minutu řeči** to dává 425 znaků syntézy na minutu hovoru **[odhad]**. České číslo jsem nenašel; Cartesia uvádí 750–800 znaků za minutu, Speechmatics ~833 [P].

| Složka | Volba | Cena | Čeština | Zdroj |
|---|---|---|---|---|
| Přepis (streaming) | **Deepgram Nova-3, jednojazyčný** | 0,0077 $/min | **ano** (`cs`) | [P] deepgram.com/pricing; developers.deepgram.com/docs/models-languages-overview |
| | Soniox real-time | 0,002 $/min | ano | [P] soniox.com/pricing |
| | Speechmatics Standard / Enhanced | 0,0075 / 0,0133 $/min | ano | [P] speechmatics.com/pricing |
| | ElevenLabs Scribe v2 Realtime | 0,0065 $/min | u Realtime jen nepřímo | [P] elevenlabs.io/pricing/api |
| | Azure real-time | 0,0167 $/min | ano | [P] prices.azure.com, westeurope |
| | Google STT v2 (chirp) | 0,016 $/min | ano (Chirp 3 jen preview) | [P] cloud.google.com/speech-to-text/pricing |
| | Mistral Voxtral Realtime 3 | 0,008 $/min | **neověřeno** | [P] docs.mistral.ai/inference/pricing |
| Syntéza | **Azure Neural (cs-CZ Antonín / Vlasta)** | 15 $ / 1M znaků → **0,0064 $/min hovoru** | ano | [P] prices.azure.com, westeurope |
| | Google WaveNet / Chirp 3 HD | 4 / 30 $ za 1M znaků | ano | [P] cloud.google.com/text-to-speech/pricing |
| | ElevenLabs Flash | 0,04 $ / 1k znaků → 0,017 $/min hovoru | ano | [P] elevenlabs.io/pricing/api |
| | Cartesia Sonic 3.6 | ~0,04 $ / 1k znaků | ano | [P] cartesia.ai/pricing |
| Model | **Claude Haiku 5.5** přes Anthropic API | 0,10 / 0,50 $ za 1M tokenů, cache 0,01 $ | ano | [P] ceník Claude API (skill claude-api, stav k 6. 10. 2026); přirážku +10 % za EU převzal dokument b-proaktivni-pilot.md, dříve odhadovaná regionální přirážka se pro přímé API nepoužívá |

**Model během hovoru:** přibližně 8 tahů na tříminutový hovor. Scénář, ceník a sloty jsou v cache (~3 000 tokenů), historie hovoru ~1 000 tokenů, výstup ~80 tokenů na tah. Vychází to pod 0,001 $/min. Do modelu dávám konzervativně **0,003 $/min**, což je i cena, kterou Retell uvádí za „Claude 5.5 Haiku“ [P, retellai.com/pricing]. Shrnutí hovoru pro Frantu stojí 0,01 Kč za hovor.

### 2.3 Hlas za minutu podle stacku

Všechny řádky obsahují telefonii, nahrávání a model. Zaokrouhlení na minuty, ticho a přepojení zvedají náklad o 10 % **[odhad]**. Telnyx AI Assistant účtuje každý hovor zaokrouhlený nahoru na 60 s [P].

| Stack | $/min | **Kč/min** | Čeština | Poznámka |
|---|---|---|---|---|
| **Vlastní: Telnyx stream + Deepgram Nova-3 + Haiku 5.5 + Azure TTS** | 0,027 | **0,65** | ano u všech složek | Nejlevnější; turn-taking, skákání do řeči a latenci stavíme sami |
| Vlastní s ElevenLabs Flash | 0,038 | 0,90 | ano | Přirozenější hlas |
| Telnyx AI Assistant (0,05 $/min engine) | 0,059 | 1,43 | **neověřeno** | [P] telnyx.com/pricing/conversational-ai |
| Vapi (0,05 $/min) + Deepgram + Azure + Haiku | 0,075 | 1,79 | ano přes zvolené poskytovatele | [P] vapi.ai/pricing; firma z USA → zpracovatelská smlouva a SCC (ADR 0026) |
| Retell (0,055 $/min infrastruktura + TTS + telefonie) | 0,088 | 2,12 | ano (dokumentace jazyků) | [P] retellai.com/pricing; firma z USA |
| ElevenLabs Agents (0,08 $/min) + Telnyx | 0,093 | 2,23 | pravděpodobně (stránka jazyků vrátila 403) | [P] elevenlabs.io/pricing/agents |
| OpenAI Realtime (speech-to-speech) | 0,05–0,46 | 1–10 | oficiálně neuvedena | [S] callsphere.ai, forasoft.com; cena roste s délkou kontextu |

**Pro výpočet používám dvě sazby:**
- **pilot (hotová platforma) 2,0 Kč/min:** Vapi, Retell nebo ElevenLabs s rezervou,
- **vlastní stack 0,7 Kč/min.**

Spike VoIP ve fázi 0 rozhodne, na kterém se startuje. Vize v sekci 13 odhadovala 1–3 Kč/min; to odpovídá platformě, ne vlastnímu stacku.

### 2.4 Náklady mimo telefon

LLM je Haiku 5.5; výpočet níže historicky obsahuje rezervu 10 % na region. Celý součet LLM násobím **×3** jako rezervu na delší kontexty, než odhaduji.

| Činnost | Tokeny (odhad) | Cena za kus |
|---|---|---|
| Rozhovor ve výloze (6 tahů) | cache 3k + 1,2k nových + 150 výstup na tah | 0,03 Kč |
| Zpráva ve vlákně (klasifikace + koncept odpovědi) | 3k cache + 1,5k + 300 | 0,008 Kč |
| Text Hlídače (připomínka, faktura z nabídky) | 1,5k + 0,8k + 250 | 0,005 Kč |
| Zeptej se paměti (sestavení dotazu) | 3k + 0,8k + 300 | 0,006 Kč |
| Krystalizace, 5 průběžných volání na diktát + 10 % eskalace na Sonnet 5.5 | | 0,04 Kč |
| Serverový přepis diktátu, fallback (30 s, Deepgram streaming) | | 0,08 Kč |
| Fotka (vision, ~1,6k tokenů) | | 0,004 Kč |
| **Pošta** (Amazon SES, příchozí i odchozí) | 0,10 $ / 1 000 mailů + 0,09 $ / 1 000 bloků po 256 kB | 0,002 Kč za mail · [P] aws.amazon.com/ses/pricing |
| **Úložiště** (Hetzner Object Storage) | 6,49 € měsíčně včetně 1 TB, pak ~6,4 € za TB | fotka 1,5 MB, nahrávka 0,4 MB: pod 0,1 Kč měsíčně na uživatele · [P] hetzner.com/storage/object-storage |
| **Server, DB, zálohy, monitoring** | ~60 € měsíčně při ~100 uživatelích | **15 Kč na uživatele** · **[odhad]** |
| **Platby** (Stripe) | běžné karty z EEA 1,5 % + 6,50 Kč, Billing ~0,7 % | 21 Kč při 690 Kč · karty [P] support.stripe.com; Billing **[odhad]** |

Hlavní závěr shodný s `docs/fable/ai-first/b-proaktivni-pilot.md`, část 5.2: **LLM mimo telefon je zanedbatelný.** I s rezervou ×3 vychází na 5–21 Kč měsíčně. Diktát přepisovaný na serveru (pro případ, že čeština v telefonu nefunguje) přidá 2–8 Kč. **Předplatné proto nemusí obsahovat kredity ani limity na AI mimo telefon.**

---

## 3. Tři profily uživatele

| | **A: málo telefonuje** | **B: středně** | **C: hodně** |
|---|---|---|---|
| Hovorů převzatých parťákem / měs. | 10 × 2,0 min | 30 × 2,5 min | 60 × 3,0 min |
| **Minuty hlasu** | **20** | **75** | **180** |
| Rozhovory ve výloze | 5 | 15 | 30 |
| Zprávy ve vlákně (příchozí i odchozí) | 30 | 80 | 150 |
| Diktáty / dotazy na paměť / texty Hlídače | 30 / 10 / 5 | 60 / 30 / 12 | 100 / 50 / 20 |
| SMS potvrzení (každý druhý hovor) | 5 | 15 | 30 |

Profil C odpovídá odhadu z vize (60 hovorů × 3 min). Profily jsou **odhad**. Skutečné rozdělení ukáže metrika „minuty hlasu na uživatele a měsíc“ (vize, sekce 12) od prvního dne.

### Náklad na řemeslníka měsíčně (Kč)

| Položka | A pilot | A vlastní | B pilot | B vlastní | C pilot | C vlastní |
|---|---:|---:|---:|---:|---:|---:|
| Hlas (minuty × sazba) | 40 | 14 | 150 | 52 | 360 | 126 |
| SMS potvrzení + shrnutí hovoru | 15 | 15 | 45 | 45 | 91 | 91 |
| Číslo (Telnyx, 1 $) | 22 | 22 | 22 | 22 | 22 | 22 |
| LLM mimo telefon (×3 rezerva) | 5 | 5 | 12 | 12 | 21 | 21 |
| Přepis diktátu na serveru | 3 | 3 | 5 | 5 | 8 | 8 |
| Pošta + úložiště | <1 | <1 | <1 | <1 | 1 | 1 |
| Server, DB, monitoring | 15 | 15 | 15 | 15 | 15 | 15 |
| **Celkem** | **100** | **74** | **250** | **152** | **517** | **283** |

Bez platebních poplatků; ty jsou v marži (sekce 5). **Měsíc zdarma bez telefonu** stojí u profilu B asi **32 Kč**.

### Citlivost na počet hovorů

Profil B s průměrným hovorem 2,5 min. Čísla v cenových sloupcích jsou marže při 100 minutách v tarifu a doplatku 4 Kč za minutu nad limit. Marže = (tržba − náklad − Stripe) / tržba.

| Hovorů / měs. | Minut | Náklad pilot | **390** | **690** | **990** | Náklad vlastní | **390** | **690** | **990** |
|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 0 | 0 | 54 | 82 % | 89 % | 92 % | 54 | 82 % | 89 % | 92 % |
| 10 | 25 | 119 | 66 % | 80 % | 85 % | 87 | 74 % | 84 % | 88 % |
| 20 | 50 | 185 | 49 % | 70 % | 79 % | 120 | 65 % | 80 % | 85 % |
| 30 | 75 | 250 | 32 % | 61 % | 72 % | 152 | 57 % | 75 % | 82 % |
| **40** | **100** | **315** | **15 %** | **51 %** | **65 %** | **185** | **49 %** | **70 %** | **78 %** |
| 60 | 150 | 445 | 21 % | 47 % | 60 % | 250 | 54 % | 69 % | 76 % |
| 80 | 200 | 575 | 24 % | 44 % | 56 % | 315 | 57 % | 68 % | 75 % |
| 120 | 300 | 836 | 27 % | 41 % | 51 % | 446 | 60 % | 67 % | 73 % |

Jak tabulku číst:
- **Nejhorší bod je uživatel, který přesně vyčerpá limit** (40 hovorů, 100 min). Nad limit už marži drží doplatek.
- **Pilotní platforma a cena 390 Kč nejdou dohromady.** U uživatele na limitu zbývá 15 %, a to bez fixních nákladů.
- **Na vlastním stacku je marže nad 49 % ve všech bodech.**
- **Jeden hovor stojí zhruba 6,5 Kč na platformě a 3,3 Kč na vlastním stacku**, včetně SMS a shrnutí. Kdo chce odhad od oka: **10 hovorů navíc = 33–65 Kč měsíčně**.

### Fixní náklady pilotu (mimo model na uživatele) [odhad]

| Položka | Měsíčně |
|---|---:|
| Servery Hetzner (aplikace, DB, hlasový orchestrátor) | ~1 000 Kč |
| Apple Developer Program (99 $ ročně) / Google Play (25 $ jednorázově) | ~180 Kč |
| Monitoring a chyby, doména, maily | ~500 Kč |
| **Celkem** | **~1 700 Kč** |

Při 10 platících uživatelích je to ~170 Kč na uživatele. **Pilot se neplatí sám a nemusí.** Smysl má ověřit ochotu platit a skutečné minuty. Bod zvratu při 690 Kč a profilu B na pilotní platformě: ~4–5 uživatelů na pokrytí fixních nákladů.

---

## 4. Trh: s čím se cena porovná

| Kdo | Co | Cena měsíčně bez DPH | Zdroj |
|---|---|---|---|
| Kotva řemeslnických aplikací pro jednoho (research 01) | nabídky, faktury, kalendář | **~299 Kč** | docs/research/01-konkurence-a-ux.md |
| **KALKULite** | Parťák: 25 AI dotazů denně, nabídky a faktury s QR, ARES · Mistr: 75 AI dotazů denně, kalendář, trasy, protokoly · Profík: neomezené AI | 299 / 599 / 1 199 Kč, ročně 2 990 / 5 990 / 11 990 Kč. Teď všechny tarify zdarma v zaváděcí akci. Zda jsou ceny s DPH, není uvedeno | [P] kalkulite.cz/#cenik |
| **Fakturoid** | fakturace; nabídky až v nejvyšším tarifu | Na lehko 164 · Na každý den 231 · Na maximum 429 Kč (s DPH 199 / 279 / 519) | [P] fakturoid.cz/cenik |
| **Jobber AI Receptionist** | hovory a SMS 24/7, rezervace; jen USA, Kanada, Velká Británie | doplněk **29 $ (633 Kč) za 30 konverzací**, pak 0,79 $ (17 Kč) za konverzaci; v tarifu Plus v ceně. Navíc tarif Core 29–49 $ → **celkem ~1 270–1 700 Kč** | [P] help.getjobber.com/en/articles/receptionistpowered-by-jobber-ai/, getjobber.com/pricing |
| CloudTalk AI recepční | AI příjem hovorů, SK/CZ trh | od 99 € (2 410 Kč) za 200 minut + telefonní tarif od 25 € za uživatele; nad limit 0,50 € (12 Kč) za minutu | [S] blog cloudtalk.io |
| Housecall Pro CSR AI / ServiceM8 Phone Agent | AI příjem hovorů | cena nezveřejněná; třetí strany uvádějí u HCP ~200–500 $ | [S] |
| Česká AI recepční s veřejnou cenou v Kč | | nenalezena | |

Postavení na trhu:
- **Proti české kotvě (299 Kč)** je Remeslobot dražší, protože obsahuje telefon. Nikdo v Česku nemá parťáka, který převezme hovor.
- **Proti AI recepčním (Jobber, CloudTalk)** je výrazně levnější a mluví česky.
- **Jobber účtuje za konverzaci 17 Kč, CloudTalk za minutu 12 Kč.** Náš doplatek **4 Kč za minutu** (~10 Kč za hovor) je pod oběma.

---

## 5. Doporučení pro pilot

### 5.1 Tarif

- **Jeden tarif „Parťák“**, stejný obsah ve všech třech cenových bodech. Mění se jen cena, aby experiment měřil ochotu platit, ne rozdíl v produktu.
- **100 minut hlasu v ceně**, zhruba 40 převzatých hovorů. Pokryje profil B (75 min) s rezervou; profil A využije pětinu.
- **Nad limit 4 Kč za minutu**, účtováno po sekundách v souhrnu.
  - Řemeslník si nastaví měsíční strop doplatku, výchozí 200 Kč.
  - Po dosažení stropu přejde parťák do **krátkého režimu**: „Franta je na montáži, zavolá vám zpátky. Řekněte mi jméno a o co jde.“ Hovor trvá do 30 s, nic se nerezervuje, Franta dostane vzkaz. Nic se neztratí (slib 3) a náklad je pod 1 Kč na hovor.
  - Při 80 % limitu bublina: „Tento měsíc jsem převzal hovory za 80 minut, zbývá 20. Nastavit strop?“
- **Co se počítá do minut:** jen hovory, které parťák převzal. Kontakt označený jako soukromý dostane jednu větu („Franta vám zavolá zpátky“) a do limitu se nepočítá. Výloha, mail, diktát a paměť **nemají limit**, protože stojí jednotky korun.
- **Měsíc zdarma bez telefonu** (podle vize). Náklad ~30 Kč na zkoušejícího. Telefon se zapne až po zadání karty.
- **Roční platba = 2 měsíce zdarma** (Q18).

### 5.2 Tři cenové body

| Bod | Bez DPH | S DPH (pro neplátce) | Ročně (10 měsíců) bez DPH | Co testuje |
|---|---:|---:|---:|---|
| **Nízký** | **390 Kč** | 472 Kč | 3 900 Kč | Kotva trhu + telefon: jdou řemeslníci do práce jen kousek nad 299 Kč? |
| **Cílový** | **690 Kč** | 835 Kč | 6 900 Kč | Cena „zaplatí se první zakázkou“: na úrovni KALKULite Mistr, pod polovinou Jobberu s recepční |
| **Vysoký** | **990 Kč** | 1 198 Kč | 9 900 Kč | Strop: blízko Jobber Core + recepční, pořád pod CloudTalk |

Většina sólo řemeslníků jsou neplátci DPH a platí tedy cenu s DPH. **Ceny ve výloze, v aplikaci a v rozhovorech uvádět s DPH**, jinak je komunikace matoucí.

### 5.3 Marže podle profilu

Marže = (tržba − variabilní náklad − Stripe) / tržba. Bez fixních nákladů pilotu. Tržba u profilu C obsahuje doplatek za 80 minut nad limit (320 Kč).

| Cena | Profil | Tržba | Náklad pilot | **Marže pilot** | Náklad vlastní | **Marže vlastní** |
|---|---|---:|---:|---:|---:|---:|
| **390** | A málo | 390 | 100 | **70 %** | 74 | **77 %** |
| | B středně | 390 | 250 | **32 %** | 152 | **57 %** |
| | C hodně | 710 | 517 | **24 %** | 283 | **57 %** |
| **690** | A málo | 690 | 100 | **82 %** | 74 | **86 %** |
| | B středně | 690 | 250 | **61 %** | 152 | **75 %** |
| | C hodně | 1 010 | 517 | **46 %** | 283 | **69 %** |
| **990** | A málo | 990 | 100 | **87 %** | 74 | **90 %** |
| | B středně | 990 | 250 | **72 %** | 152 | **82 %** |
| | C hodně | 1 310 | 517 | **58 %** | 283 | **76 %** |

### 5.4 Jak pilot vést

1. **Fáze 0 (rozhovory):** ochotu platit zjišťovat na všech třech bodech: „Za kolik by to bylo levné, drahé, příliš drahé?“ Při 10 rozhovorech je to jediný statisticky užitečný signál.
2. **Pilot:** 10 řemeslníků nestačí na tři kohorty. Doporučení:
   - každému nabídnout jeden bod (losem, 3–4 lidé na bod),
   - sledovat konverzi z měsíce zdarma na placený, retenci a důvody odchodu,
   - sledovat **minuty na uživatele**. Pokud medián vyjde nad 100 minut, zvednout minuty v tarifu, ne cenu.
3. **Pravidla rozhodování po pilotu:**
   - **Vyhraje 390 Kč:** postavit vlastní hlasový stack, než se přidá dalších 20 uživatelů, nebo snížit minuty v tarifu na 60.
   - **Vyhraje 690 nebo 990 Kč:** hotová platforma může zůstat déle. Vlastní stack se vyplatí, až fixní práce na něm (orchestrátor, skákání do řeči) bude levnější než úspora ~1,3 Kč/min × minuty všech uživatelů.
   - **Medián minut pod 30:** zvážit 60 minut v tarifu a nižší cenu.
4. **Spike VoIP ve fázi 0 musí odpovědět na:**
   - zda Telnyx české mobilní nebo národní číslo umí hlas i SMS,
   - zda Telnyx dovolí koupit čísla na Remeslobot pro jeho uživatele,
   - latenci a češtinu stacku Deepgram Nova-3 + Haiku 5.5 + Azure cs-CZ v hluku,
   - cenu české SMS brány se Sender ID.

---

## 6. Co je neověřené

| Předpoklad | Proč na něm záleží | Jak ověřit |
|---|---|---|
| Profily A/B/C (počty hovorů a délky) | Celý model nákladů | Metrika minut na uživatele od prvního dne pilotu |
| Parťák mluví ~50 % hovoru, ~850 znaků za minutu | Náklad syntézy | Logy pilotu |
| Historický odhad regionální přirážky +10 % | Zanedbatelný vliv | Ověřit ceny pro zvoleného poskytovatele |
| Čeština u Telnyx AI Assistant, Voxtral Realtime 3, OpenAI Realtime | Výběr stacku | Spike, 30 nahrávek |
| Telnyx: SMS na mobilním nebo národním čísle, podmínky nákupu čísel pro třetí osoby | Jedno číslo na řemeslníka | Portál Telnyx, podpora |
| Česká SMS brána ~1 Kč za SMS | Úspora ~2 Kč za SMS | Ceník brány (např. GoSMS, SMSbrána) |
| Stripe Billing ~0,7 % | Malý vliv | stripe.com/cz/pricing |
| Server ~15 Kč na uživatele, fixní náklady ~1 700 Kč měsíčně | Bod zvratu | Faktury po prvním měsíci |
| Zda jsou ceny KALKULite s DPH | Srovnání s kotvou | Dotaz u KALKULite |
| Jobber 99 $ za recepční | Uvádějí jen třetí strany; primární zdroj říká 29 $ za 30 konverzací | Počítám s 29 $ |
