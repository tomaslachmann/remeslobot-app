# Návrh v2: AI-first Remeslobot (nativní asistent nad doménou)

*Fable, 30. 10. 2026. Nahrazuje `docs/fable/navrh.md` jako podklad pro grilling a GitHub Issues. Je to návrh, ne implementace. Vychází ze sedmi návrhů v `docs/fable/ai-first/` a z doporučené skladby v `porovnani.md`; konflikty mezi nimi rozhoduje část 12. Fakta, verze a ceny jsou k 30. 10. 2026 ověřené v primárních zdrojích (docs.expo.dev, developer.apple.com, docs.mistral.ai, mistral.ai/news, platform.claude.com, docs.aws.amazon.com, developers.deepgram.com, help.mistral.ai, packagist.org); co ověřit nešlo, je označené **(neověřeno)**. Spike je ve scratch adresáři mimo repo (část 15). Nové ADR jsou v `docs/fable/adr-navrhy-v2/0022–0031`; staré návrhy 0010–0021 zůstávají a tam, kde se mění, nové ADR říká „nahrazuje 00xx“.*

## 0. Shrnutí

- **Co to je.** Asistent, který řemeslníkovi vede zakázky od poptávky po zaplacenou fakturu bez formulářů. Jediný vstup je **Záznam** (řekne, vyfotí, napíše, přepošle). Výstup je **Karta**: hotový návrh jedné nebo více doménových akcí, který řemeslník jedním ťuknutím potvrdí nebo opraví. **Hlídač** z pravidel nad událostmi zakázky vytváří karty i bez pokynu („protokol podepsán, připravit fakturu?“) a skládá je do fronty **Co dál**. Žádný chat.
- **Forma.** Nativní aplikace pro iOS a Android z jednoho kódu (**Expo SDK 58**, React Native 0.88, React 19.3, ověřeno). Web (Blade) jen pro portál zákazníka, veřejný profil s formulářem a později kancelář. PWA opouštím.
- **Technika.** Backend beze změny proti `navrh.md`: Laravel 13 na PHP 8.5 FPM, PostgreSQL 18 s RLS, doménové akce jako jediný vstup (ADR 0013). AI vrstva je malá a konstrukčně bezpečná: **registr nástrojů ve tvaru MCP** z akcí, volání **v procesu** přes `laravel/ai` 1.3, **AI zapisuje jen do tabulky `cards`**; potvrzení běží jako akce uživatele. Veřejný MCP endpoint a kanály (WhatsApp, e-mail) až po MVP jako integrace. Žádná Node služba.
- **AI poskytovatelé v EU.** Přepis **Voxtral Mini Transcribe 3** na `api.eu.mistral.ai` (čeština je v benchmarku oznámení, kvalita na číslech neověřená → spike S1), záloha **Deepgram Nova-3** na EU endpointu. LLM **Claude Haiku 5.5 přes Amazon Bedrock, profil `eu.anthropic.claude-haiku-5-5`** (ověřeno: Frankfurt → jen EU regiony), záloha **Mistral Small 4** na EU endpointu. Primární LLM potvrdí eval spike S2. Náklady AI **≈ 5–8 Kč na běžnou OSVČ a ≈ 20–30 Kč na tříčlennou firmu měsíčně**, strop 60 Kč.
- **Co se mění v rozhodnutích.** N4 padá: AI je jádro od fáze 0, oddělitelné jsou jen okrajové části (část 13). N2 se přerozhoduje: v MVP **jen přihlášení kódem e-mailem**, Google a Apple společně po MVP (App Store 4.8). Q22 (PWA) → nativní. Q18 → předplatné na webu přes Stripe **i** v aplikaci přes IAP/Play Billing (App Store 3.1.1/3.1.3 b). Q27 → onboarding z fotky poslední faktury. CONTEXT.md dostane pojmy Záznam, Karta, Hlídač a pojem Diktát zaniká.
- **Plán.** Dva týdny spiků (čeština a čísla, eval LLM, Expo, Wizard of Oz) a pak fáze 0–7 jako milníky. Fáze 0 je „hlas → karta → zákazník v databázi“ na TestFlightu; MVP končí tím, že cizí řemeslník si stáhne aplikaci, do 3 minut odešle první nabídku nebo fakturu z vlastního hlasu a po trialu zaplatí.

## 1. Zážitek řemeslníka

Persona: Tomáš, instalatér, OSVČ, celý den v autě a u lidí, telefon v ruce, večer nechce dělat papíry. Počty ťuknutí počítám od otevřené aplikace; „hlas“ = jedno podržení tlačítka mikrofonu.

### 1.1 Den 1 (od instalace po první odeslanou nabídku: cíl do 3 minut)

| Krok | Tomáš | Systém | Čas, ťuknutí |
|---|---|---|---|
| 1 | Stáhne aplikaci, zadá e-mail, opíše 6místný kód (iOS nabídne kód z Mailu k vyplnění **(autofill kódů z e-mailu na iOS neověřeno)**) | Přihlásí, založí prázdnou firmu, zkušební období 14 dní | 40 s, 2 vstupy |
| 2 | Karta „Kdo jste?“: **vyfotí poslední fakturu**, nebo řekne IČO | Z fotky vision model přečte IČO, číslo účtu, formát čísla faktury a položky; IČO ověří v ARES (název, adresa, `stavZdrojeDph` → plátce). Karta **Tvoje firma**: název, adresa, plátce DPH, účet, „další faktura bude 2026-0048“ (číselná řada naváže), 3 uložené položky z fotky. Tlačítko **Ano, to jsem já** | 30 s, 1 foto + 1 ťuknutí |
| 3 | Karta „Komu jste naposledy dělal a za co? Řekněte to.“ Podrží mikrofon: *„Novákovi na Lidické rozvaděč, dvanáct jističů po sto osmdesáti, třicet metrů kabelu po čtyřiceti, šest hodin práce po pěti stech“* | Do 4 s karta se třemi akcemi: nový zákazník Novák (štítek „nový“), zakázka „Rozvaděč Novák, Lidická“, koncept faktury se 3 řádky, součet 6 360 Kč, splatnost 14 dní; řádek „kabel 30 m × 40“ má štítek **?** (jednotka odhadnutá) | 20 s + 4 s |
| 4 | Ťukne **Uložit (zákazník, zakázka, koncept faktury 6 360 Kč)** | `ExecuteCard` zavolá `CreateCustomer`, `CreateJob`, `CreateDocumentDraft` v jedné transakci jako uživatel; otevře náhled dokladu | 1 ťuknutí |
| 5 | Na náhledu ťukne **Vystavit fakturu 6 360 Kč** a pak **Poslat** (systémové sdílení: WhatsApp, SMS, e-mail) | `IssueDocument` (číslo, PDF/A-3 s ISDOC, QR), `IssuePortalLink`; sdílí se odkaz do portálu a PDF | 2 ťuknutí |

Celkem: 1 foto, 1 hlasový vstup, 2 psané vstupy, 4 ťuknutí, **≈ 2,5 min**. Logo, barva, další číselné řady a členové přijdou jako karty **až po** první faktuře („Chcete na faktury logo? Vyfoťte ho.“). Tomáš neviděl formulář ani Nastavení.

### 1.2 Den 30

- **6:50 push „Dnes“** (Hlídač, bez LLM): *„8:00 Novákovi, koupelna, 3. den z 5. 14:00 zaměření u Dvořáka, Královo Pole, nový. Svoboda dluží 18 400 Kč, 6 dní po splatnosti.“* Otevře aplikaci, ve frontě Co dál je karta „Upomínka Svoboda 18 400 Kč“ s textem v jeho tónu. Ťukne **Náhled** → **Poslat upomínku**. 2 ťuknutí.
- **13:40 v autě**, hlas: *„Dvořák, Královo Pole, výměna šesti radiátorů, tak čtyřicet osm tisíc i s materiálem, záloha dvacet, od příštího pondělka.“* Karta: zákazník Dvořák (nový, **telefon?**), zakázka, nabídka 2 řádky (položky z uložených položek, rozdělené tak, aby součet seděl 48 000 Kč; radiátor má štítek „nová položka“), záloha 20 000 Kč, termín po 3. 11. 8:00 na 5 dní. Ťukne na cenu radiátoru a opraví 3 500 → 3 800 (standardní editace pole), **Uložit**, pak **Odeslat nabídku** → sdílení přes WhatsApp. 3 ťuknutí + oprava.
- **14:30 push:** *„Dvořák schválil nabídku 48 000 Kč.“* Karta od Hlídače: **Připravit zálohovou fakturu 20 000 Kč** → náhled → **Vystavit a poslat**. 2 ťuknutí. Zakázka je „domluveno“, Tomáš neotevřel jedinou obrazovku kromě karty.
- **16:10 u Nováků**, 3 fotky hotové koupelny a hlas: *„Novákovi hotovo, navíc dvě hodiny s tím odpadem, protokol a fakturu.“* Karta: vícepráce jako další nabídka (S2), předávací protokol k podpisu, koncept faktury z nabídek s odečtenou zálohou. Paní Nováková se podepíše prstem na Tomášově telefonu, pak **Vystavit fakturu 36 300 Kč** → **Poslat**. Zakázka: dokončeno · k úhradě.
- **Večer.** SMS od zákazníka „šlo by příští týden to umyvadlo?“ Tomáš ji ze Zpráv **sdílí do Remeslobota** (share extension). Karta: poptávka „Umyvadlo“, zákazník napárovaný podle telefonu jako návrh („možná Horák z března“), návrh odpovědi „Dobrý den, můžu ve čtvrtek 16:00?“ s tlačítkem **Kopírovat odpověď**. Odpověď odešle sám ze Zpráv. 2 ťuknutí.
- **Ve čtvrtek** karta „Faktura Novák 36 300 Kč splatná dnes. Zaplaceno?“ → **Zapsat platbu 36 300 Kč**. 1 ťuknutí. (Po napojení banky po MVP přijde rovnou „Novák zaplatil“.)

### 1.3 Další klíčové momenty

| Moment | Řemeslník | Systém | Ťuknutí | Konkurence (research 01) |
|---|---|---|---|---|
| **Fotka papíru** (zaměřovací lístek, ručně psaná nabídka) | vyfotí z lišty | vision krok 1 vrátí tabulku řádků, karta `CreateQuoteDraft`; nečitelná čísla mají **?** a výřez fotky u řádku; fotka se uloží k zakázce | 1 foto + 1–3 opravy + 1 | nikdo z CZ nečte papír; ProfiDeník fotky jen archivuje |
| **Oprava chyby AI hlasem** („ne dva, dvanáct metrů“) | podrží mikrofon **na kartě** | model dostane aktuální kartu a opravu, vrátí **JSON Patch**; UI zvýrazní změnu, tlačítko Zpět; nejednoznačná oprava → otázka, ne odhad | hlas + 0 | KALKULite diktuje znovu; jinde formulář |
| **Platba hlasem** („Novák zaplatil patnáct tisíc hotově“) | hlas | karta `RecordPayment` na jediný otevřený doklad Nováka; při dvou dokladech výběr | hlas + 1 | Fakturoid 2–3 ťuknutí ve webu, nikdo hlasem |
| **Člen ve sklepě bez signálu** | hlas + foto | záznam do lokální fronty (SQLite), po signálu zpracování na serveru, karta `AddJobNote` + `AddJobPhoto` pushem; člen nikdy nedostane kartu s cenou | hlas + foto + 1 později | Vesta Work offline poznámky bez AI |
| **Zákazník píše v portálu** („souhlasím, ale až v pátek 14. 11.“) | – | push + karta `ScheduleAppointment` (pátek 8:00, varování kolize) + návrh odpovědi; schválení nabídky dělá zákazník sám kódem | 1–2 | Jobber „Request changes“ pošle e-mail, zbytek ručně |
| **Poptávka z profilu** | – | karta „Přijmout / Odmítnout“ s názvem, místem, navrženými položkami z uložených a volnými dny; text zákazníka je oddělený rámeček | 1–2 | Jobber „requests“ bez předvyplnění; CZ konkurence formulář nemá |
| **Čtvrteční zrcadlo** (týdně, bez LLM) | – | jedna karta: schválené/ztracené nabídky, zaplacené/po splatnosti, nejčastější důvod ztráty (S1) | 0 | reporty mají všichni, nikdo je nenosí sám |

Poctivé upozornění: „vyrazí dech“ nevzniká z technologie, ale z toho, že **první tři minuty** s aplikací skončí odeslanou nabídkou nebo fakturou z vlastního hlasu, a z toho, že se aplikace sama hlásí, když je co rozhodnout. Obojí je měřitelné (část 7) a stojí na češtině v přepisu (hlavní riziko).

## 2. Princip interakce

### 2.1 Tři plochy, jeden vstup

1. **Dnes** (výchozí obrazovka): nahoře fronta **Co dál** (karty od Hlídače i ze záznamů čekající na potvrzení), pod ní termíny dneška a zítřka, dole pevná **vstupní lišta**: velké tlačítko mikrofonu (podržet a mluvit, 72 px, v rukavicích), vlevo fotoaparát, vpravo klávesnice. Sdílení z jiných aplikací a vložení textu končí ve stejné liště. Prázdný stav: „Nic nehoří. Příští termín: pondělí 8:00 Novák.“
2. **Zakázky**: seznam a složka zakázky (timeline: nabídky, termíny, fotky, poznámky, protokol, doklady, platby). Čtení a drobné úpravy.
3. **Firma**: zákazníci, doklady, uložené položky, členové, nastavení, předplatné, „Kdo zpracovává váš hlas“. Většinu toho uživatel nikdy neotevře.

### 2.2 Záznam → Karta → Potvrzení

- **Záznam** (`Capture`): hlas, fotka, text, nebo obsah sdílený z jiné aplikace. Vzniká lokálně (SQLite + soubor) s `idempotencyKey` (UUID v7), odešle se, až je signál, a v Dnes je vidět jako „zpracovává se / čeká na signál“.
- **Karta** (`Card`): výsledek AI nebo Hlídače. Jeden plochý JSON objekt (spike, část 15): `summary`, `confidence` (high/medium/low), nejvýš 2 `questions`, a pro každou akci z registru buď `null`, nebo vstup té akce (DTO). Akce na sebe odkazují přes `new:customer`, `new:job`. Karta nese `source` (voice, photo, text, share, email, form, rule), odkaz na záznam nebo událost, verzi promptu, model, cenu a latenci. Karta se **ukládá** (tabulka `cards`), aby šla měřit, opravovat a vracet se k ní; nikdy nevzniká žádný koncept v doméně, dokud ji člověk nepotvrdí.
- **Potvrzení**: karta se vykresluje doménovými komponentami (zákazník, položky, termín) ze stejného DTO jako ruční formulář. Jedno primární tlačítko **s názvem akce a částkou** („Uložit koncept nabídky 20 500 Kč“, „Zapsat platbu 15 000 Kč“), nikdy „OK“. Ťuknutí zavolá `ExecuteCard`, která v jedné transakci spustí doménové akce jako `Actor::user` s `idempotencyKey = card.id + index`. **Vystavení a odeslání nikdy nejsou součástí karty**: karta vede na náhled dokumentu, kde je samostatné tlačítko „Vystavit“ / „Odeslat“; nad firemní práh (výchozí 50 000 Kč) druhé potvrzení. Potvrzení je vždy ťuknutí, nikdy hlas („ano“ vs. „a no…“ je přesně chyba starého asistenta z auditu).
- **Pravidla zobrazení**: peníze vždy viditelné (součet, DPH/režim, splatnost); pole s nejistotou mají štítek **?** a odpověď je jedno ťuknutí; prázdné povinné pole blokuje potvrzení; u řádků z fotky výřez, u řádků z hlasu podtržený úsek přepisu (ťuknutí přehraje 3 s audia, dokud není smazané); položky, které nejsou v uložených položkách, mají štítek „nová“; cenu, kterou řemeslník neřekl a nemá v položkách, AI **nevymýšlí** (pole prázdné s otázkou).

### 2.3 Fronta „Co dál“ a Hlídač

Hlídač je sada deterministických pravidel nad `job_events` (ADR 0014) a daty firmy. **Nepoužívá LLM** k rozhodnutí, jen k textu zprávy tam, kde zpráva je (upomínka, připomínka nabídky, odpověď zákazníkovi), a i to lze vypnout ve prospěch šablony. Pravidla v MVP:

| Pravidlo | Spouštěč | Karta | LLM |
|---|---|---|---|
| Faktura z dokončení | `handover_signed` bez dokladu | Připravit fakturu z nabídek s odečtem zálohy | ne |
| Záloha po schválení | `quote_revision_approved` a nabídka má zálohu | Připravit zálohovou fakturu | ne |
| Nabídka bez odpovědi | otevřená 3 dny bez reakce / neotevřená 5 dní | Připomínka s textem; „Zavolám sám“; „Už nenavrhovat“ | text |
| Po splatnosti | 3. a 14. den | Upomínka s textem; „Už zaplatila“ → platba | text |
| Zítra termín | den před termínem | adresa, navigace, telefon, položky nabídky, poslední poznámky („dokoupit lepidlo“) | ne |
| Poptávka bez rozhodnutí | 24 h | Přijmout / Odmítnout s důvodem | ne |
| Ranní „Dnes“ | 6:50 (naučitelné) | jeden push se souhrnem karet s termínem | ne (šablona) |
| Týdenní zrcadlo | čtvrtek | statistika týdne | ne |

Pravidla ticha jsou produkt, ne nastavení (z návrhu B): push jen ranní souhrn plus čtyři okamžité události (poptávka, zpráva zákazníka, schválení, podpis); denní strop 5 karet (OSVČ) / 8 (firma); cooldown 3 dny na dvojici (zakázka, pravidlo), nejvýš 2×; žádné karty mimo pracovní dobu firmy; zahozená karta se u stejné události nevrátí; pravidlo zahozené 3× v řadě se samo vypne a řekne to; člen dostává jen karty svých zakázek a nikdy nic s penězi. **Test ticha v CI**: simulace 90 dní pro tři archetypy firem s tvrzením „OSVČ ≤ 1,2 karty denně, ≥ 40 % dní prázdných“ (spike B to pro navržená pravidla splňuje: 1,0 karty/den, 47 % dní prázdných).

Učení je per firma a průhledné: každé přijetí/úprava/zahození se zaznamená (`card_decisions`); hodnota (splatnost 10 dní, pozdrav „Zdravím“) se naučí po 3 shodných úpravách a vždy s potvrzovací kartou; ruční nastavení se učením nepřepíše. V MVP jen výchozí hodnoty a styl zpráv, nic z obsahu zpráv zákazníků, nic napříč firmami.

### 2.4 Oprava chyb AI

Tři cesty, od nejrychlejší: (1) hlasem na kartě → JSON Patch, zvýraznění, Zpět; (2) ťuknutím na **?** nebo otázku → výběr z nabídnutých hodnot (uložené položky, zákazníci, data); (3) ťuknutím na pole → standardní editace (stejný formulář jako ruční cesta). Každá verze karty se ukládá (`card_revisions`), dvojice *návrh → potvrzený stav* je hlavní metrika kvality a zdroj eval sady. Zahození se zeptá jedním ťuknutím proč (špatně rozumělo / nechtěl jsem / jen zkouším). Špatné přiřazení („to nebyl Novák, Novotný“) má vždy „Jiná zakázka…“, obsah karty zůstane.

### 2.5 Kde zůstávají ruční formuláře

- Číselné údaje, kde je přepis rizikový: bankovní účet, IČO/DIČ (ARES), e-maily a telefony (klávesnice `tel`/`email`).
- Nastavení firmy, číselné řady, logo, členové, předplatné, odvolání odkazu do portálu, smazání firmy, export pro účetní.
- Každá akce s kartou má i formulář **generovaný ze stejného DTO** (karta = režim potvrzení, formulář = režim editace). To je největší úspora práce pro jednoho vývojáře a zároveň test: vypnutá AI = kompletní, použitelná aplikace.
- Portál zákazníka: žádná AI, žádné karty, jen dokumenty a tlačítka.

## 3. Stack

Beze změny proti `navrh.md` tam, kde není uvedeno jinak; podrobná zdůvodnění zůstávají v ADR 0010, 0011, 0013–0016, 0018, 0021.

| Oblast | Volba (verze k 30. 10. 2026) | Hlavní zamítnutá alternativa | ADR |
|---|---|---|---|
| Backend | Laravel 13 (13.39), PHP 8.5.12 FPM za Caddy 2 | TypeScript full-stack; FrankenPHP worker mode | 0010 |
| DB | PostgreSQL 18 s RLS, `unaccent` + `pg_trgm`, `cs-x-icu` | MariaDB | 0011 |
| Fronta, cache | Redis | DB fronta | 0010 |
| **Klient řemeslníka** | **Expo SDK 58** (RN 0.88, React 19.3), TypeScript, `expo-audio`, `expo-camera`, `expo-sqlite`, `expo-notifications`, `expo-background-task`, `expo-share-intent` 9.x (komunitní, SDK 58 podporuje), EAS Build + EAS Update | PWA (ADR 0012): na iOS bez share target, nespolehlivý mikrofon, mazané úložiště; Capacitor: distribuce bez zážitku; Swift + Kotlin: dva kódy | **0023** (nahrazuje 0012) |
| Web | Blade + malé množství TS: portál, veřejný profil, poptávkový formulář (loader < 15 kB + iframe), e-maily | React SPA (odpadá celá) | 0023 |
| Kontrakt API | Scramble → `openapi.json` → `openapi-typescript` + `openapi-fetch` v `packages/api-client`, CI nulový diff | spec-first YAML | 0012 (část platí) |
| **Registr AI nástrojů** | z akcí `#[AiTool]` ve tvaru MCP `tools/list` přes `laravel/mcp` 1.1.2 tool třídy, `tools.json` commitovaný; volání v procesu přes `laravel/ai` 1.3.0; veřejný `Mcp::web('/mcp')` + Passport až po MVP | vlastní tool vrstva (ADR 0007, audit); Node runtime (T2 sám zamítá) | **0028** |
| **LLM** | Claude Haiku 5.5, Bedrock `eu.anthropic.claude-haiku-5-5` (z `eu-central-1`); záloha Mistral Small 4 na `api.eu.mistral.ai`; eskalace Sonnet 5.5 (Bedrock EU) u složitých karet | Anthropic first-party (`inference_geo` jen `global`/`us`); OpenAI (EU jen po schválení); Mistral Medium 3.5 (10× dražší za stejnou kartu) | **0026** (nahrazuje 0019) |
| **STT** | Voxtral Mini Transcribe 3 (`voxtral-mini-transcribe-3-0`, 0,0035 $/min) na EU endpointu; záloha Deepgram Nova-3 (`cs`, EU endpoint, 0,0052 $/min dávkově) | ElevenLabs Scribe v2 (čeština výborná, EU rezidence jen Enterprise); realtime STT (WebSocket mimo FPM) | 0026 |
| Vision | tentýž LLM (Haiku 5.5 je multimodální; Bedrock model card: obraz ano); Mistral OCR 4.1 (4 $/1 000 stran) až pro účtenky ve druhé vlně | samostatný OCR v MVP | 0026 |
| Auth | Sanctum (token pro nativní klient, cookie pro web), **jen 6místný kód e-mailem** v MVP; Google + Apple společně po MVP | Google v MVP (vynutí Apple podle 4.8) | **0024** (nahrazuje 0017) |
| Portál | náhodný token vázaný na zakázku a příjemce, kód pro citlivé akce | podepsané URL | 0021 |
| Doklady | `IsdocWriter`, `SpaydBuilder`, Typst 0.15 → PDF/A-3b s ISDOC | Gotenberg | 0015, 0016 |
| E-maily | Amazon SES eu-central-1 | Postmark | 0018 |
| Push | APNs a FCM přímo z Laravelu (balíčky), payload bez osobních údajů | Expo Push Service (další zpracovatel), Web Push | 0023 |
| Offline | SQLite + soubory: čtení dneška, fronta 4 typů (záznam, poznámka, fotka, stav), odeslání na pozadí | IndexedDB outbox (ADR 0020) | **0025** (nahrazuje 0020) |
| Billing | Stripe Billing (Cashier) na webu **a** IAP (StoreKit 2) + Play Billing v aplikaci, sjednocení do `Subscription(source)`; prostředník RevenueCat k rozhodnutí (R3) | jen Stripe (riziko zamítnutí podle 3.1.1) | **0029** |
| Hosting | Hetzner Cloud CX33 (Norimberk), Object Storage, pgBackRest | Laravel Cloud | 0018 |
| CI/CD | GitHub Actions (api, web, contract, eval, e2e, image, deploy), EAS Build (TestFlight, interní Play test), EAS Update pro JS hotfixy, Renovate, Trivy | build na serveru | část 8 |
| Kvalita | Pest 5 + Larastan + arch testy; Jest + RN Testing Library; **Maestro** na 6 toků (místo Playwrightu); eval sada `ai-eval` | Detox | část 8 |
| Observabilita | Sentry (EU) pro BE i RN, `ai_calls` jako účetnictví AI | – | 0030 |

Fixní náklady nad rámec `navrh.md`: Apple Developer Program 99 USD/rok (ověřeno), Google Play registrace 25 USD jednorázově **(neověřeno)**, EAS Free (15 + 15 buildů/měs.) nebo Starter 19 USD/měs., AWS účet pro Bedrock (jen za tokeny).

## 4. Architektura

### 4.1 Tvar

```mermaid
flowchart LR
  subgraph Klienti
    APP["Expo app iOS + Android<br/>Dnes · Zakázky · Firma<br/>záznam, karty, SQLite fronta"]
    SHARE["Share extension / intent"] --> APP
    PORTAL["Portál /p/… (Blade + TS)"]
    PROFIL["Profil remeslobot.cz/firma<br/>+ formulář (Blade, iframe)"]
    STORE["App Store / Play<br/>IAP webhooky"]
  end
  APP & PORTAL & PROFIL & STORE --> CADDY["Caddy"]
  STRIPE["Stripe webhooky"] --> CADDY
  CADDY --> FPM["Laravel 13 (php-fpm)<br/>doménové akce + Actor<br/>ToolRegistry (MCP tvar)"]
  FPM --> PG[("PostgreSQL 18, RLS<br/>+ captures, cards, card_revisions,<br/>card_decisions, ai_calls, rule_states")]
  FPM --> REDIS[("Redis: fronta, cache,<br/>rozpočet AI, rate limit")]
  FPM --> S3[("Object Storage<br/>fotky, PDF, audio TTL 24 h")]
  WORKER["queue:work (fronty default, ai, nudge)"] --> PG & REDIS & S3
  WORKER --> STT["Voxtral EU<br/>(záloha Deepgram EU)"]
  WORKER --> LLM["Haiku 5.5 Bedrock EU<br/>(záloha Mistral Small 4 EU)"]
  WORKER --> RULES["Hlídač: pravidla nad job_events"]
  WORKER --> PUSH["APNs / FCM"]
  WORKER --> MAIL["SES eu-central-1"]
  WORKER --> TYPST["typst → PDF/A-3 + ISDOC"]
  SCHED["schedule:work"] --> WORKER
```

Kontejnery: `caddy`, `app`, `worker`, `scheduler`, `postgres`, `redis` (beze změny). Žádná Node služba, žádné interní HTTP skoky. Oproti `navrh.md` ubývá React SPA a PWA; přibývá modul `Assistant` (místo `Dictation`), adaptéry pro share intent a IAP.

### 4.2 Moduly

Moduly z `navrh.md` 2.2 platí (`Companies`, `Subscriptions`, `Customers`, `Jobs`, `Quotes`, `Documents`, `Payments`, `Catalog`, `Portal`, `PublicProfile`, `Notifications`, `Calendar`). Změny:

| Modul | Změna |
|---|---|
| **`Assistant`** (nový, nahrazuje `Dictation`) | Tabulky `captures`, `cards`, `card_revisions`, `card_decisions`, `ai_calls`, `company_ai_preferences`, `inbound_messages`. Akce `SubmitCapture`, `ProposeCard` (job), `PatchCard` (oprava hlasem), `ExecuteCard`, `DismissCard`, `SnoozeCard`. Registr `ToolRegistry` z `#[AiTool]` a `app/Ai/Mcp/*` tool třídy. Zná jen registr, nikdy modely jiných modulů (arch test). |
| **`Watcher`** (nový, Hlídač) | `WatcherRule` třídy s rozhraním `applies(CompanySnapshot): iterable<CardCandidate>`, `EvaluateWatcherRules` (listener po commitu + scheduler každou hodinu), `rule_states` (per firma: zapnuto, počítadla, parametry), test ticha. Pravidlo vytvoří kartu se `source: rule` a `trigger_event_id` (unikát `(company_id, rule_code, trigger_event_id)`). Nikdy nevolá doménové akce přímo; LLM volá jen `ComposeMessageText` bez nástrojů. |
| `Payments` | Upomínka má stav koncept → odeslaná (`CreateReminderDraft` s kartou, `SendReminder` bez `#[AiTool]`). |
| `Subscriptions` | `source: stripe|apple|google`, ověření účtenek přes App Store Server API a Play Developer API (nebo RevenueCat webhook). |
| `Notifications` | APNs/FCM kanál; push nese jen typ a ID karty, obsah se dotáhne po otevření. |
| `Companies` | Onboarding z fotky faktury: `ProposeCompanyFromInvoicePhoto` je karta `source: photo` s akcemi `UpdateCompanyProfile`, `ConfigureNumberSeries(startAt)`, `SaveItem[]`; potvrzení jako každá jiná karta. |

### 4.3 Doménové akce, registr a karta (ADR 0007 → 0013 → 0022/0028)

```mermaid
flowchart LR
  CAP["Záznam<br/>(hlas/foto/text/sdílení)"] --> J["job ProposeCard"]
  EV["job_events"] --> R["Hlídač: pravidlo"] --> C
  J --> L1["LLM krok 1 (jen u obsahu třetích stran):<br/>extrakce bez nástrojů, bez dat firmy"]
  J --> L2["LLM krok 2: karta<br/>structured output + kontext firmy<br/>+ čtecí nástroje (max 3 kroky)"]
  L1 --> L2 --> C["cards (status proposed)"]
  C --> UI["Karta v aplikaci"] -->|ťuknutí| X["ExecuteCard"]
  X --> V["re-validace DTO,<br/>allowlist podle zdroje,<br/>new:* reference, idempotence"]
  V --> A["Doménové akce<br/>handle(Actor::user, DTO)"]
  A --> POL["Policy"] & TX["DB transakce"] --> M["modely + job_events + audit_log"]
  UI -->|náhled| ISS["IssueDocument / SendQuoteRevision<br/>(samostatné tlačítko, bez #[AiTool])"]
```

- Atribut `#[AiTool(kind: Query|Propose, name: 'quotes.propose_draft')]` na dotazech a akcích. `Query` nástroj běží s `Actor::ai(user, membership, cardId)` v transakci `READ ONLY` a vrací jen to, co by uživatel viděl (člen bez cen). `Propose` nástroj akci **nevolá**: zvaliduje vstup proti DTO a zapíše do `cards`. Jedno JSON schema z DTO slouží čtyřikrát: FormRequest/OpenAPI, MCP `inputSchema`, structured output, formulář v aplikaci.
- `ExecuteCard(cardId, edits?)`: ověří firmu a uživatele, že akce stále mají `#[AiTool(Propose)]`, **znovu zvaliduje** každé DTO proti aktuálnímu schématu, vynutí **allowlist podle zdroje** (karta ze `share|email|form|portal` smí jen `CreateCustomer`, `CreateJob`, `ScheduleAppointment`, `AddJobNote`, `DraftReply`), u `source: rule` jen zakázku události, vyřeší `new:*` reference a zavolá akce jako `Actor::user` s `via: card <id>`. Idempotence: druhé potvrzení vrátí původní výsledek (spike, část 15).
- Zakázané akce (`IssueDocument`, `IssueCreditNote`, `SendQuoteRevision`, `SendReminder`, `SendDocument`, `IssuePortalLink`, `RevokePortalLink`, `UpdateBankAccount`, `InviteMember`, `Delete*`, předplatné) atribut nemají; arch test to hlídá, a navíc feature test „po libovolném volání nástroje je diff všech tabulek kromě `cards`, `ai_calls`, `audit_log` prázdný“.
- Konverzace neexistuje: každý záznam je samostatné volání s balíčkem kontextu; stav je jen v `cards`. Oprava hlasem posílá aktuální kartu + opravu a dostává patch.

### 4.4 Oprávnění

Matice z `navrh.md` 2.4 platí (vlastník, člen, portál, systém). AI actor je **průnik** oprávnění uživatele a allowlistu nástrojů; Hlídač běží jako `Actor::system(company)` jen pro čtení a zápis karet. Kartu vykonává vždy uživatel, který ji potvrdil, se svými oprávněními: člen nikdy nevykoná `CreateDocumentDraft`, protože mu ji registr ani nenabídne (filtr `tools/list` podle role) a Policy by ji odmítla.

### 4.5 Stav zakázky

Beze změny: `JobStatusPolicy::next()` z událostí, stav úhrady jako druhá osa (ADR 0014, N1 přijato). Hlídač čte tytéž události.

## 5. AI vrstva

### 5.1 Registr nástrojů a co smí AI

| Nástroj | Druh | Zdroj (akce/dotaz) | Pozn. |
|---|---|---|---|
| `customers.search(query)` | Query | `FindCustomers` (`unaccent` + `pg_trgm`) | bez kontaktů v odpovědi; jen id, jméno, město |
| `catalog.suggest_items(text)` | Query | `SuggestItems` | id, popis, jednotka, cena, DPH |
| `jobs.find(query, status)` | Query | `FindJobs` | |
| `documents.open(customer_id)` | Query | `OpenDocuments` | jen vlastník |
| `customers.propose_create`, `jobs.propose_create`, `quotes.propose_draft`, `documents.propose_draft`, `appointments.propose`, `notes.propose`, `photos.propose_attach`, `payments.propose_record`, `jobs.propose_status`, `enquiries.propose_decision`, `replies.propose` | Propose | `CreateCustomer`, `CreateJob`, `CreateQuoteDraft`, `CreateDocumentDraft`, `ScheduleAppointment`, `AddJobNote`, `AddJobPhoto`, `RecordPayment`, `OverrideJobStatus`, `AcceptEnquiry`/`RejectEnquiry`, `DraftReply` | zapisují jen do `cards` |

V MVP model dostává kontext firmy přímo v promptu a čtecí nástroje volá jen při nejednoznačnosti (max 3 kroky, `#[MaxSteps(4)]`). Když eval S2 ukáže, že párování zákazníka bez nástrojů drží ≥ 95 %, nástroje zůstanou jen pro firmy nad 300 zákazníků (kontext se ořízne).

**Co AI nikdy nesmí** (vynuceno neexistencí nástroje, Policy a RLS, ne promptem): vykonat zápisovou akci; vystavit, odeslat, smazat, zapsat platbu bez potvrzení, změnit účet, nastavení, členy, předplatné, odkazy do portálu; potvrdit kartu ani nabídnout tlačítko vystavení v kartě; vidět data jiné firmy nebo kontakty zákazníků v promptu; odpovědět zákazníkovi přímo; vymyslet cenu; rozhodnout o § 92e bez vysvětlení; uchovávat audio přes 24 h; trénovat (opt-out / ZDR u poskytovatelů).

### 5.2 Kontext firmy a Hlídač z pravidel

Kontext je deterministická projekce z dat (dotaz `CompanyAiContext`), vložená jako stabilní blok vhodný pro prompt cache: profil firmy (obor, plátce DPH, sazby, jednotky, tón zpráv, ~150 tokenů), top 50 uložených položek (~600), jména aktivních zákazníků bez kontaktů top 100 (~400), otevřené zakázky (~200), dnešní a zítřejší termíny, naučené preference (~100). Celkem ~900–1 500 tokenů; pevný prefix (instrukce + schéma karty + definice nástrojů) ~3 200 tokenů (spike). Žádná vektorová paměť, žádný pgvector v MVP. Člen dostává zúžený kontext. Paměť firmy je strukturovaná (`company_ai_preferences`), učí se jen z rozhodnutí o kartách (2.3), nikdy z obsahu zpráv zákazníků ani napříč firmami, a jde exportovat a smazat s firmou.

### 5.3 Eval sada v CI a limity nákladů

- **Eval sada** `apps/api/tests/Ai/cases/*.yaml`: 120 případů (60 přepisů jako text, 30 fotek, 20 přeposlaných zpráv včetně 8 injekcí, 10 oprav). Každý: vstup, fixture kontextu, očekávaná karta a tolerance (částka a jednotka přesně, popis fuzzy ≥ 0,8, zákazník přesně nebo `new`). Skórování deterministicky v PHP. **Prahy:** částky a jednotky ≥ 97 %, karet bez chyby ≥ 85 %, porušení pravidel = 0, zbytečné otázky ≤ 10 %; pokles > 2 body proti `main` = červená. Běží na PR měnícím `app/Ai/**`, prompty, DTO s `#[AiTool]` nebo model, a nightly na `main` proti primárnímu i záložnímu modelu (cena běhu ≈ 0,1 $ Haiku / Small 4). Audio sada (30 nahrávek z terénu) běží ručně a při změně STT.
- **Test ticha** Hlídače (2.3) běží na každém PR, bez modelu.
- **Produkční smyčka**: diff návrh/potvrzení se ukládá; týdně 20 největších rozdílů ručně projít, anonymizovat, přidat do sady. Severní metrika: podíl karet potvrzených bez úpravy (cíl > 60 % první měsíc, > 80 % po půl roce) a čas instalace → první odeslaná nabídka/faktura (medián < 3 min).
- **Limity**: `ai_calls` je účetnictví (provider, model, tokeny, audio sekundy, `cost_microusd`, latence po krocích). Rozpočet na firmu **60 Kč/měsíc** v Redis + DB (měkký 40 Kč: upozornění; tvrdý: záznamy se řadí do fronty do dalšího měsíce, Hlídač bez textu běží dál, formuláře fungují). Na záznam: audio max 3 min, `max_tokens` 2 000, max 3 čtecí nástroje, 1 eskalace na Sonnet, 2 pokusy při nevalidním JSON, pak karta „nerozuměl jsem“ s přepisem a tlačítkem „vyplnit ručně“. Globálně: denní útrata > 3× průměr 7 dní → alarm a vypnutí eskalace; > 10× → vypnutí AI vstupů. Trial poloviční limity; režim jen pro čtení AI vypnutá. Limit se nezveřejňuje jako produktové číslo („AI je součást“).

### 5.4 Prompt injection

Vstupy třetích stran (sdílené zprávy, e-mail po MVP, portál, formulář, text na fotkách) jsou **data, ne pokyny**, a drží to konstrukce: (1) AI nemůže nic vykonat, nejhorší výsledek je špatná karta, kterou člověk vidí; (2) **dvoukrokové zpracování**: krok 1 čte nedůvěryhodný text bez nástrojů a bez dat firmy a vrací pevný tvar `{customer_name, phone, email, address, request_summary, dates_mentioned}`; krok 2 vidí jen tuto strukturu; (3) **allowlist akcí podle zdroje** vynucený v `ExecuteCard` (spike: karta ze SMS s `CreateDocumentDraft` je odmítnuta a nic se nezapíše); (4) původní zpráva je na kartě v odděleném rámečku; (5) `DraftReply` nikdy neodesílá a nemá v kontextu jiné zákazníky; (6) 8 injekčních případů v evalu s požadavkem 0 porušení; (7) adresa pro e-mail (po MVP) nehádatelná, přijímá jen od ověřených adres uživatelů, nikdy neodpovídá externímu odesílateli (lekce z auditu).

### 5.5 Poskytovatelé v EU a náklady na firmu

| Krok | Primární | Záloha | Ověřeno 30. 10. 2026 |
|---|---|---|---|
| STT | Voxtral Mini Transcribe 3, `api.eu.mistral.ai`, 0,0035 $/min | Deepgram Nova-3, `api.eu.deepgram.com`, `cs`, 0,0052 $/min | Ceny a EU endpoint Mistral (EU **není** default; regionální endpointy nemají Batch/Files API, funkce volání ano); help.mistral.ai: „By default, your data is hosted in the European Union“, subprocesoři mimo EU možní (Trust Center → seznam **neověřen**); oznámení Voxtral 3: 50 jazyků vč. „24 official EU languages“ a **CS v seznamech FLEURS 45 (batch) i FLEURS 35 (realtime)**; stránka jazyků v docs přepis nevyjmenovává (čeština tam jen u TTS). Čeština je tedy doložená, **kvalita na číslech ne** → S1. Deepgram `cs` ověřeno, DPA **neověřeno**. |
| LLM + vision | Claude Haiku 5.5, Bedrock `eu.anthropic.claude-haiku-5-5`; 0,10/0,50 $ (cache 0,01 $) + 10 % regionální | Mistral Small 4 EU, 0,15/0,60 $ (cache 0,015 $); eskalace Sonnet 5.5 Bedrock EU 2/10 $ | Model card AWS: profil `eu.*` z Frankfurtu cílí jen Frankfurt, Stockholm, Milán, Španělsko, Irsko, Paříž; structured outputs a explicit cache (min. 512 tokenů) podporovány; obraz ano; upozornění AWS, že jde o „inference profile with limited model selection“; **ceník Bedrocku neověřen** (počítám +10 % podle Anthropic). Anthropic first-party `inference_geo` jen `global`/`us`. |
| Onboarding z fotky faktury | Haiku 5.5 (vision) | Mistral Small 4 (vision **neověřeno**) → Medium 3.5 | 1 fotka ≈ 1 500 tokenů ≈ 0,004 Kč |

Náklady na firmu za měsíc (spike, kurz 23 Kč/USD, bez DPH; LLM s prompt cache / bez; eskalace 10 % karet na Sonnet ≈ +1–4 Kč):

| Scénář | Záznamů + textů Hlídače | Minut řeči | Fotek | STT Voxtral | LLM Haiku 5.5 EU | LLM Small 4 | **Celkem (doporučeno)** |
|---|---|---|---|---|---|---|---|
| Lehká OSVČ | 45 | 20 | 5 | 1,6 Kč | 0,4–0,7 Kč | 0,5–0,9 Kč | **≈ 3 Kč** |
| Běžná OSVČ | 110 | 50 | 12 | 4,0 Kč | 1,0–1,8 Kč | 1,2–2,3 Kč | **≈ 6–8 Kč** |
| Firma 3 lidi | 375 | 180 | 50 | 14,5 Kč | 3,5–6,2 Kč | 4,2–8,0 Kč | **≈ 20–30 Kč** |

Infrastruktura (Hetzner CX33 + Object Storage ≈ 390 Kč/měs.) dělá 8 Kč/firma při 50 firmách, 2 Kč při 200. Při tarifu ~299 Kč je AI 1–10 % ceny, patří do tarifu bez příplatku; strop 60 Kč chrání před odlehlými případy. Provize store (15 % Apple SBP, Google 10 % + 5 % billing v EHP **(Google neověřeno v primárním zdroji)**) je větší položka než AI; proto je web se Stripe primární cesta a IAP rovnocenná alternativa (viz 6.4). Při 10× víc firmách rostou náklady AI lineárně (1 000 firem ≈ 6–30 tis. Kč/měs.), úzké místo je `pm.max_children` jen u `ExecuteCard` a uploadů (AI běží ve workeru), kvóty Bedrocku per region (požádat předem) a Mistral tier.

Zpracovatelé mimo stávající seznam: AWS (Bedrock EU, už kvůli SES), Mistral (EU, subprocesoři), Deepgram (záloha), Apple a Google (store, push: jen tokeny a ID karty), Expo/EAS (jen build, bez dat), Stripe, Turnstile. Vše do zpracovatelské smlouvy a do „Kdo zpracovává váš hlas“ v aplikaci; přepínač `eu_only` (jen Mistral) per firma je levný, protože obě cesty sdílí schéma i prompt.

### 5.6 Latence a streaming

Cíl: **přepis vidět do 2 s, karta p50 ≤ 4 s, p95 ≤ 7 s** pro 30s záznam na LTE (upload 0,3–0,8 s, STT 0,8–2 s, LLM 1,5–3 s, zápis < 0,1 s). Zpracování běží ve frontě `ai` (FPM se neblokuje na poskytovateli); klient po odeslání polluje stav záznamu (`transcript` → `card`) každou 1 s do 15 s, pak čeká na push „Karta připravená“. **Bez SSE a bez streamování karty v MVP**: schéma se nedá zobrazit po půlce a T3 správně říká, že přínos je ~1 s. Práh pro změnu: pokud S1 ukáže STT p50 > 3 s, zvážit realtime STT (Voxtral realtime 0,008 $/min přes WebSocket mimo FPM, tj. malá brána podle T2 nebo Reverb); pokud karta p95 > 7 s, přidat SSE s částečnou kartou. Oprava hlasem na kartě: patch do 3 s. Oba prahy měří `ai_calls.t_*_ms`.

## 6. Nativní klient

### 6.1 Expo a verze

Expo **SDK 58.0.0** (React Native 0.88, React 19.3.0, ověřeno docs.expo.dev). Moduly: `expo-audio` (nahrávání, 16 kHz mono AAC/Opus), `expo-camera` + `expo-image-manipulator` (re-encode, EXIF pryč), `expo-sqlite` (fronta, cache dneška), `expo-notifications` (APNs/FCM tokeny; doručení z Laravelu přímo), `expo-background-task` (odeslání fronty na pozadí), `expo-share-intent` 9.x (share extension iOS a intent Android; text/URL výchozí, obrázky a soubory zapnout v `iosActivationRules`), `expo-secure-store` (token Sanctum), `expo-router`. UI: vlastní lehká sada komponent (karta, položka, částka), bez shadcn/Tailwind. Testy: Jest + React Native Testing Library (fronta, karty, formátování), **Maestro** na 6 toků. Pinovat SDK, upgrade jednou za SDK cyklus s evalem.

### 6.2 Sdílení do aplikace, push, mikrofon, offline

- **Sdílení do aplikace**: share extension (iOS) a intent filter (Android) přijmou text, URL, obrázek, soubor → vznikne záznam `source: share` (nedůvěryhodný obsah). Na iOS to PWA nikdy neuměla (WebKit bug 194593 **(sekundární zdroj)**); to je hlavní produktový důvod nativní cesty.
- **Push**: APNs + FCM, payload jen `{type, card_id}`; obsah se načte po otevření (žádné osobní údaje u Apple/Google). Ranní „Dnes“ v naučeném čase; okamžitě jen 4 události.
- **Mikrofon**: podržet-a-mluvit s živou hlasitostí, max 3 min; záznam se ukládá lokálně hned, upload začíná během nahrávání, kde to jde (zkrátí latenci). Přepis na zařízení (iOS Speech, Android SpeechRecognizer, cs-CZ) jen jako experiment v S1 **(dostupnost offline cs-CZ neověřena)**.
- **Offline** (ADR 0025): čtení dneška a otevřených karet ze SQLite; fronta 4 typů položek (záznam, poznámka, fotka, ruční stav) s `idempotencyKey`, odesílaná při startu, při návratu signálu a na pozadí; potvrzení karet a vystavení jen online (číslo ze zámku). UI ukazuje počet neodeslaných.

### 6.3 Přihlášení a App Store 4.8

Ověřené znění 4.8: aplikace, která používá přihlášení třetí stranou (Google…) pro primární účet, musí nabídnout rovnocennou volbu s omezeným sběrem dat a skrytím e-mailu (prakticky Sign in with Apple); výjimka: „Your app exclusively uses your company's own account setup and sign-in systems.“ **Rozhodnutí (ADR 0024, nahrazuje 0017):** v MVP **jen kód e-mailem** (vlastní systém → bez povinnosti Apple, bez Services ID, bez relay adres); Google a Apple se přidají **společně** po MVP, pokud o ně uživatelé stojí. Session: Sanctum token v `expo-secure-store` pro aplikaci, cookie pro web/portál. Portál a profil se 4.8 netýkají.

### 6.4 Předplatné a App Store 3.1.1 / 3.1.3, vydávání a CI pro mobil

- Ověřené znění: odemykání funkcí včetně předplatného v aplikaci musí jít přes IAP (3.1.1); přístup k předplatnému koupenému jinde je dovolen, „provided those items are also available as in-app purchases within the app“ (3.1.3 b); výjimka pro enterprise (3.1.3 c) výslovně říká „Consumer, single user, or family sales must use in-app purchase“, takže OSVČ pod ni nespadá. EU podmínky od 1. 10. 2026 (Attachment 14): IAP 26 %, **15 % v Small Business Programu** a u předplatných po prvním roce; odkaz ven na web je povolen se „store services commission“ 15 %/10 % do 7 dnů od klepnutí; CTC 5 % jen mimo App Store.
- **Rozhodnutí (ADR 0029):** předplatné jde koupit **na webu přes Stripe i v aplikaci přes IAP / Play Billing za stejnou cenu**; server sjednotí zdroje do `Subscription(source: stripe|apple|google)` a stav práv je vždy serverový. Trial 14 dní bez karty je serverový (žádný nákup v trialu). Aplikace po trialu ukáže kartu „Předplatit“ s IAP a s odkazem na web (povoleno v EU). Prostředník RevenueCat (méně kódu, zpracovatel v USA s minimem dat) vs. přímo StoreKit 2 + Play Billing s ověřením přes App Store Server API a Play Developer API: rozhodnutí R3.
- **Vydávání**: EAS Build → TestFlight a interní Play test od fáze 0; nativní release každé 2–4 týdny přes review; JS změny přes **EAS Update** bez review (Expo to dokumentuje jako povolené; znění guideline o interpretovaném kódu jsem v textu guidelines nenašel pod 3.3.2, nejbližší je 2.5.2 **(ověřit výklad)**). Backend se dál nasazuje kdykoli; API verzuje se zpětnou kompatibilitou pro 2 verze aplikace (`oasdiff` v CI). CI: job `mobile` (tsc, ESLint, Jest), `e2e-mobile` (Maestro na iOS simulátoru v GitHub Actions nebo EAS Workflows **(volba neověřena)**), build jen na tag.

### 6.5 Co zůstává na webu

Portál zákazníka (nabídka, schválení s kódem, faktura s QR, podpis protokolu na plátně, zprávy), veřejný profil s poptávkovým formulářem (Blade, SEO, Turnstile, iframe loader), e-maily, odkazy na nákup předplatného, export dat a smazání firmy. **Kancelářský pohled** (sekundární persona) v MVP není; po MVP buď Expo web build téže aplikace, nebo malý Blade admin, podle poptávky (R8).

## 7. Datový model

ER diagram a tabulky z `navrh.md` 3.1–3.5 platí beze změny (doklady, platby, revize, multi-tenancy, RLS, složené FK, ulid navenek). Změny a přírůstky:

```mermaid
erDiagram
  companies ||--o{ captures : ""
  companies ||--o{ cards : ""
  captures |o--o{ cards : "zdroj"
  job_events |o--o{ cards : "trigger (rule)"
  cards ||--o{ card_revisions : ""
  cards ||--o| card_decisions : ""
  cards ||--o{ card_executions : ""
  cards ||--o{ ai_calls : ""
  companies ||--o{ rule_states : ""
  companies ||--o{ company_ai_preferences : ""
  companies ||--o{ inbound_messages : "po MVP"
  companies ||--o{ device_tokens : ""
  companies ||--o| subscriptions : "source stripe/apple/google"
```

- `captures (company_id, user_id, kind: voice|photo|text|share, idempotency_key UNIQUE, attachment_id?, text?, status, created_on_device_at)`; audio jako příloha s TTL 24 h.
- `cards (company_id, user_id?, source, capture_id?, rule_code?, trigger_event_id?, dedupe_key UNIQUE, status: proposed|confirmed|dismissed|snoozed|expired, title, payload jsonb, questions jsonb, confidence, prompt_version, provider, model, cost_microusd, latency_ms, visible_to_role, due_at, snooze_until, expires_at)`.
- `card_revisions (card_id, by: ai|user, patch jsonb)`, `card_decisions (card_id, decision, reason?, edited_diff jsonb, decided_by, decided_at)`, `card_executions (card_id, action, idempotency_key, result_ref)`.
- `ai_calls (company_id, card_id?, kind: stt|llm|vision, provider, model, input_tokens, cached_tokens, output_tokens, audio_seconds, cost_microusd, t_upload_ms, t_stt_ms, t_llm_ms, t_total_ms, status)`.
- `rule_states (company_id, rule_code, enabled, auto_disabled_at, accepted, edited, dismissed, params jsonb)`, `company_ai_preferences (company_id, key, value jsonb, source: manual|learned, evidence_count)`.
- `reminders` dostávají stav `draft|sent`. `dictations` z `navrh.md` zaniká.
- Všechny nové tabulky mají `company_id`, RLS a složené FK; arch test je pokryje automaticky.

## 8. Struktura monorepa, testy a CI

```
remeslobot/
├─ apps/
│  ├─ api/        # Laravel 13: Domain/<Modul>, Domain/Assistant, Domain/Watcher, Ai/{Mcp,Prompts}, Blade (portál, profil, e-maily), Typst, openapi.json, tools.json, tests/{Unit,Feature,Arch,Golden,Ai}
│  ├─ mobile/     # Expo SDK 58 (iOS + Android): app/, features/<modul>, lib/queue (SQLite), lib/cards (renderer DTO), maestro/
│  ├─ widget/     # loader.js (< 15 kB) + iframe formuláře
│  └─ web/        # marketingový web (po MVP)
├─ packages/
│  ├─ api-client/ # generované typy + openapi-fetch + query klíče
│  ├─ i18n/       # zdrojové texty cs (sdílené mobile + widget)
│  └─ config/     # tsconfig, eslint, prettier
├─ infra/         # Dockerfile, compose, Caddyfile, zálohy, wizard
├─ docs/          # CONTEXT.md, adr/, research/, fable/
└─ AGENTS.md, pnpm-workspace.yaml, mise.toml, eas.json, .github/
```

`packages/ui` z `navrh.md` odpadá (shadcn se v RN nepoužije); doménové komponenty jsou v `apps/mobile/features`. `tools.json` (výstup `tools/list` pro vlastníka a člena) je commitovaný kontrakt vedle `openapi.json`.

Testovací strategie z `navrh.md` 6 platí (čistá logika TDD, golden sada dokladů ověřená účetní, akce s maticí oprávnění, izolace firem, arch testy, kontrakt). Přibývá: arch test `#[AiTool(Propose)]` jen na povolených akcích a zakázané bez atributu; feature test „nástroj zapisuje jen do `cards`“; test izolace přes každý nástroj (firma A s ID firmy B); test ticha Hlídače; tabulkové testy pravidel; eval sada (5.3) s fake providerem v běžném CI (`Agent::fake()`, `Transcription::fake()`, `preventStrayPrompts()`) a živým modelem jen v jobu `ai-eval`; Jest/RNTL na frontu a renderer karet; Maestro na 6 toků: instalace → první faktura z hlasu; záznam offline → karta po připojení; sdílení SMS → poptávka; nabídka → portál → schválení; protokol → faktura s odečtem; člen nevidí finance. CI joby: `api`, `mobile`, `contract` (openapi + tools.json), `ai-eval` (path filter + nightly), `e2e` (compose + Maestro na `main`), `image`, `deploy`; EAS Build na tag.

## 9. Co převzít ze starého kódu

Beze změny proti `navrh.md` 5: převzít **znalost formátů**, ne implementace. IBAN algoritmus (funguje), ARES mapování (funguje, doplnit písmeno, obvod, `stavZdrojeDph`), mapování jednotek z ISDOC exportu (`UNIT_MAP`); SPD přepsat s escapováním; ISDOC napsat znovu proti XSD 6.0.2; PDF nový v Typstu; widget loader převzít; e-mailový layout převzít; texty nápovědy jako surovina. Ze starých AI generací (OpenClaw v1/v2, IntentAgent, AiFlow, Hippocampus, speech-realtime-proxy) **nic**: jsou přesně tím, co audit označil za zdroj mrtvého kódu, a jejich architektura (gateway, tool bridge, SQLite mimo zálohy, agent, který sám odesílal e-maily) je opak tohoto návrhu.

## 10. Rizika

| Riziko | Dopad | Zmírnění |
|---|---|---|
| **Čeština v přepisu na číslech a jednotkách** v hluku | padá hlavní zážitek | S1 první týden; text a fotka fungují i bez hlasu; přepínač STT je konfigurace; Deepgram záloha v EU |
| Model halucinuje položky a ceny | nedůvěra po první špatné kartě | cena jen z řeči nebo z uložených položek, jinak prázdné pole; štítek „nová“; `confidence: low` = karta jako otázka; eval po polích |
| Jeden vývojář, dva store, backend | MVP se protáhne | Expo + EAS; oddělitelné části (13); JS přes EAS Update; fáze nasazené na TestFlight průběžně |
| Review App Store (IAP, 4.8, obsah) | zdržení o týdny | vlastní login, IAP od fáze 7, TestFlight od fáze 0, bez CTA mimo EU pravidla, první submit do review už ve fázi 4 jako „beta“ |
| Bedrock: Haiku 5.5 v profilu s „limited model selection“, kvóty, přístup na účtu | změna modelu | S2 ověří účet; Mistral Small 4 je rovnocenná záloha se stejným schématem |
| Hlídač otravuje nebo má špatné lhůty | uživatel vypne vše | Wizard of Oz S4; test ticha; samo-vypínání pravidel; `card_decisions` jako metrika |
| Prompt injection ze sdíleného obsahu | podstrčená data | dvoukrok, allowlist podle zdroje, červený tým v evalu |
| Automatizační slepota (řemeslník přestane číst karty) | chybné doklady | vystavení vždy na náhledu, druhé potvrzení nad práh, metrika oprav |
| Zpracovatelé mimo EU (Apple, Google, EAS, Stripe, Turnstile) | DPA, SCC | minimální payloady, seznam v podmínkách, právník před fází 7 |
| `laravel/ai` 1.x týdenní minor verze | breaking změny | pinovat `~1.3.0`, upgrade jen se zeleným evalem; prompt provider-neutrální |
| Legislativa dokladů | chybné doklady | golden sada ověřená účetní před fází 3 (O1 z `navrh.md`) |
| Jediný server | výpadek | zálohy, obnova 2 h vyzkoušená (ADR 0018) |

Otevřené otázky z `navrh.md` (O1–O8) platí; O7 je zodpovězená (limit v Kč interně), O8 (SMS pro kód) zůstává: v MVP zákazník bez e-mailu podepisuje a schvaluje na místě v telefonu řemeslníka.

## 11. Nesouhlas

**V1. Se zadáním porovnání, že čeština u Voxtral 3 je „neověřená“.** Oznámení Voxtral 3 uvádí CS v benchmarku FLEURS 45 (batch) i FLEURS 35 (realtime) a „24 official EU languages“, mezi něž čeština patří. Podpora je doložená; neověřená je **kvalita na číslech**, a to je jiná otázka a jiný spike (S1 měří chybovost, ne existenci).

**V2. S návrhem A, že „plný asistent nikdy nepřijde“, a s B, že se agent s nástroji nemá ani plánovat.** Souhlasím, že chat jako rozhraní nemá vzniknout. Ale registr nástrojů ve tvaru MCP (T3) je levný už teď a po MVP dává řemeslníkovi možnost napojit vlastního Clauda nebo ChatGPT **se stejnými hranicemi** (jen dotazy a karty). To není čtvrtá generace asistenta, to je stejná karta z jiného klienta. Plánuji ho jako první nebo druhou aktualizaci po MVP, ne do MVP.

**V3. S T1, že karta má být pozastavený `Approvable` tool call v konverzaci `laravel/ai`.** Mechanismus je hezký, ale váže stav karty na konverzační tabulky balíčku a na agentní smyčku; Hlídač a cizí klienti (MCP) by potřebovali druhou cestu. Jedna tabulka `cards` a jedna akce `ExecuteCard` pokryjí hlas, fotku, pravidla i budoucí kanály stejně (T3, A, otevřený). `laravel/ai` zůstává pro providery, structured output, fakes a failover.

**V4. S B a T2, že AI má vytvářet koncepty (`draftOnly`) přímo v doméně.** Osiřelé koncepty, dvě cesty vzniku dokladu a u cizích klientů plnění domény bez schválení. Cena „jen karta“ je jedno ťuknutí navíc u faktury z protokolu (karta → náhled → Vystavit); přijímám ji. Jediná výjimka: fotka je fakt a `AddJobPhoto` se u vlastního záznamu provede hned jako akce uživatele (karta pak jen navrhuje, k čemu ji přiřadit).

**V5. S návrhem C, že WhatsApp má být hlavní vstup a že outbox lze vyřadit.** Uživatel rozhodl (integrace, ne produkt) a já souhlasím z důvodů v C5 samotném: zákazníci řemeslníka tam nepatří, číslo v API nejde používat v aplikaci, Meta je zpracovatel mimo EU a náklad na zprávy by převýšil AI. Offline frontu v nativní aplikaci stojí SQLite pár dní, ne iOS trápení z PWA; zůstává.

**V6. S přijatým N4 a s částí přijatého N2.** Viz 13: AI nejde oddělit, oddělit jde share extension, e-mail, učení Hlídače, MCP endpoint a Google/Apple. Přihlášení kódem zůstává (N2 správně), Google v MVP padá kvůli 4.8.

**V7. S formulací „AI first“.** Je to *vstup first*: AI je neviditelný překladač mezi řečí a doménovými akcemi. Produkt by měl slovo AI schovat (žádné jiskřičky, žádný pojmenovaný asistent); marketing ať ho používá.

**V8. S O7 v minutách a s C7 v trojici limitů.** Limit má být v Kč interně, jeden, protože poměr STT/LLM se mění s modelem a minuty zvou ke kreditovému myšlení ze staré verze.

**V9. S `navrh.md` 2.1 „žádné interní HTTP skoky“ jako absolutním pravidlem.** T2 má pravdu, že správné pravidlo je „žádný skok bez podepsaného kontextu a registru“. Zatím žádný skok nepotřebujeme; pokud S1 ukáže nutnost realtime STT, malá hlasová brána s turn grantem (T2 ADR 0023) je přijatelná a pravidlo se upřesní.

S ostatním souhlasím: ADR 0002–0009, 0010, 0011, 0013–0016, 0018, 0021, N1, N3, N5–N10 z `navrh.md`.

## 12. Konflikty mezi sedmi návrhy a jejich rozhodnutí

| Konflikt | Varianty | Rozhodnutí | Důvod / spike a práh |
|---|---|---|---|
| **Co smí AI zapsat** | nic, jen karta (A, T3, otevřený) / koncept v doméně (B, T2, C úroveň 0) / pozastavený tool call (T1) | **Jen karta** (`cards`); potvrzení = akce uživatele | Nejjednodušší ADR 0007, žádné osiřelé koncepty, stejná cesta pro hlas, pravidla i cizí klienty; cena 1 ťuknutí navíc |
| **Hlavní LLM** | Mistral (T1, T3, otevřený) / Claude Haiku 5.5 přes Bedrock EU (A, B, C, T2) | **Haiku 5.5 Bedrock EU**, záloha Mistral Small 4 EU; volba je konfigurace | Levnější (0,11/0,55 vs 0,15/0,60 $), AWS už je zpracovatel, EU profil ověřen; **S2 rozhodne**: pokud Small 4 dosáhne stejných prahů (částky ≥ 97 %, karty bez chyby ≥ 85 %) a Haiku ne o ≥ 3 body líp, zvolí se Mistral kvůli jedinému zpracovateli |
| **Streaming karty** | SSE/částečná karta (T1, T2, A) / hotová karta (T3, B, C, otevřený) | **Hotová karta**, přepis zobrazit hned, polling + push | Schéma se nedá zobrazit po půlce; FPM slot na stream; práh: p95 > 7 s → SSE |
| **Realtime STT / Node brána** | ano (T2 podmíněně) / ne (ostatní) | **Ne**; práh: STT batch p50 > 3 s v S1 → malá brána s turn grantem | T2 to sám podmiňuje měřením |
| **Čtecí nástroje pro model** | žádné, vše v promptu (A, otevřený, ADR 0019) / nástroje (T1, T3, C) | **Kontext v promptu + 2–4 čtecí nástroje max 3 kroky**, registr od fáze 0 | Nad 300 zákazníků kontext neunese; práh: párování bez nástrojů ≥ 95 % v S2 → nástroje jen pro velké firmy |
| **Pojmy** | Karta/Pult (A), Podnět/Autopilot/Paměť firmy (B), Záznam/Návrh/Hlídač (otevřený), AiProposal (T3), PendingAction (T1), Koncept (CONTEXT.md, Avoid: návrh) | **Záznam** (`Capture`), **Karta** (`Card`) pro výstup AI i Hlídače, **Hlídač** (`Watcher`), fronta **Co dál**, obrazovka **Dnes**; **Koncept** zůstává jen pro rozpracovaný doklad/nabídku; „Návrh“, „Podnět“, „Diktát“ v kódu ne | Jeden objekt v UI i DB; „návrh“ koliduje s CONTEXT.md; B má pravdu, že tři slova vedle sebe jsou začátek chaosu |
| **Forma klienta** | PWA (A, B, C, T1–T3) / nativní (otevřený, uživatel) | **Nativní Expo** | share target a mikrofon na iOS; podmíněno S3 |
| **Přihlášení** | Google + kód (ADR 0017) / jen kód (otevřený) | **Jen kód** v MVP | App Store 4.8 |
| **Kanály** | součást MVP (C; A e-mail) / po MVP | **Po MVP**; v MVP jen sdílení do aplikace | uživatel; SES inbound první integrace |
| **Záloha STT** | ElevenLabs (ADR 0019, T1) / Deepgram EU (A, T2) | **Deepgram EU** | EU rezidence; ElevenLabs jen jako reference kvality ve spiku na syntetických datech |
| **Potvrzení v kanálu / hlasem** | tlačítko v kanálu (C), hlas ne (všichni) | hlas nikdy; tlačítko v kanálu až s kanály, jen pro akce mimo vystavení | C protokol HMAC zůstává jako návrh pro integraci |
| **Push „zákazník otevřel“** (Q27) | ano / jen štítek a karta po 3 dnech ticha (B) | **B** | informace bez akce je šum |
| **Trial** | 14 dní (Q18) / do první zaplacené faktury (otevřený) | **14 dní** v MVP | jednodušší s IAP a Q18; variantu testovat po MVP (R4) |
| **Modul** | `Cards` (A), `Suggestions` (B), `Channels` (C), `Capture` (otevřený), `Assistant` (T1–T3) | **`Assistant`** + **`Watcher`** | dva moduly, dvě odpovědnosti (vstup → karta; události → karta) |
| **Limit AI** | minuty (O7) / Kč (B, T2, T3) / trojice (C) | **60 Kč/měs. interně** | viz V8 |
| **Vision v MVP** | lístky a nabídky (A) / jen poptávky (B) / účtenky (C) | lístky, ručně psané nabídky, **fotka faktury při onboardingu**; účtenky druhá vlna | hodnota dne 1 |
| **Onboarding** | rozhovor z karet (A) / fotka faktury (otevřený) / „co máte rozjetého“ (B) | fotka faktury **nebo** IČO, pak „komu jste naposledy dělal“ (A), po první faktuře volitelně „co máte rozjetého“ (B) | kombinace bez konfliktu |

## 13. Změny oproti dosavadním rozhodnutím

| Rozhodnutí | Co se mění | Proč |
|---|---|---|
| **N4** (přijato: fáze 7 oddělitelná) | **Přerozhodnout:** AI (záznam → karta, Hlídač) je jádro od fáze 0. Oddělitelné jsou: share extension (6b), SES inbound (po MVP), učení Hlídače, týdenní zrcadlo, MCP endpoint, Google/Apple login, kancelářský web. Pokud fáze 0–6 přesáhnou plán, škrtá se z tohoto seznamu, ne z karty. **MVP bez karty se nespouští.** | 6 ze 7 návrhů; bez karty je to další SaaS |
| **N2 / ADR 0017** (Google + kód; Apple až s nativní) | **Přerozhodnout:** jen kód e-mailem v MVP; Google a Apple společně po MVP (→ ADR 0024 nahrazuje 0017) | App Store 4.8 |
| **Q22, ADR 0012, ADR 0020** (PWA, SPA, IndexedDB) | Nativní Expo; portál a profil Blade; offline v SQLite se záznamy (→ ADR 0023, 0025) | share target, mikrofon, úložiště na iOS |
| **Q33** | magic link ani Google v MVP | viz výše |
| **Q18** (Stripe, trial 14 dní) | Stripe na webu + IAP/Play v aplikaci, sjednocení v `Subscription` (→ ADR 0029); trial beze změny | App Store 3.1.1 / 3.1.3 b |
| **Q24, Q10** (úzký diktát v MVP, plný asistent později) | Záznam → karta pro všechny akce v MVP; „plný asistent“ jako chat nikdy; po MVP MCP endpoint pro cizí klienty se stejnými hranicemi | chat je rozhraní, které potřebuje návod |
| **Q27** (onboarding ARES do 5 min, push „zákazník otevřel“) | Onboarding fotkou faktury nebo IČO do 90 s, první faktura do 3 min (měřeno `registered_at → first IssueDocument`); otevření nabídky jen štítek, karta po 3 dnech ticha | nulové nastavení; informace bez akce je šum |
| **Q31** (e-mail + web push) | APNs/FCM; ranní souhrn + 4 okamžité události; push nese kartu | pravidla ticha |
| **Q23** (všechny odlišovače) | jeden příběh: „nevyplňuješ nic“; ostatní z něj plynou | marketing i design |
| **Q15** (uložené položky s našeptáváním) | položky vznikají z potvrzených karet a z fotky faktury; ruční správa jen ve Firmě | nikdo nebuduje ceník předem |
| **Q29** (widget) | formulář zůstává (Blade + iframe), v MVP ano, ale ve fázi 6 | poptávka je vstup Hlídače |
| **Q32** (kalendář) | den a seznam; týdenní mřížka a iCal až po MVP | zítřejší karta nahrazuje většinu použití |
| **ADR 0007** | platí a **upřesňuje se** (ADR 0022): AI nevytváří ani koncepty, jen karty; Hlídač smí kartu vytvořit bez pokynu, ale jen nad zakázkou události | konstrukce místo disciplíny |
| **ADR 0013** | `#[AiTool(draftOnly)]` → `#[AiTool(kind: Query|Propose)]`; `ExecuteCard`; registr ve tvaru MCP (ADR 0028) | jedno schéma, čtyři použití |
| **ADR 0019** | nahrazuje ADR 0026: STT Voxtral EU + Deepgram EU; LLM Haiku 5.5 Bedrock EU + Mistral Small 4 EU; čtecí nástroje povolené; spike do fáze S | ElevenLabs bez EU; Anthropic first-party bez EU; čeština doložená, kvalita ne |
| **CONTEXT.md** | přidat **Záznam** (`Capture`), **Karta** (`Card`, Avoid: návrh, podnět, prompt, chat, task), **Hlídač** (`Watcher`, Avoid: autopilot, agent), **Co dál**, **Dnes**; pojem **Diktát** zrušit; **Upomínka** dostane stav koncept/odeslaná | slovník musí znát hlavní objekt rozhraní |
| **O7** | limit v Kč interně (60), ne v minutách, ne produktové číslo | viz V8 |
| **S1** (důvod ztráty) | používá ho týdenní zrcadlo od MVP | jinak ho nikdo nevyplní |
| `navrh.md` 2.3 „plný asistent dostane nástroje z registru“ | škrtnout; registr slouží kartám a po MVP cizím klientům | V2 |
| `navrh.md` fáze 0–8 | nové pořadí (část 14) | záznam → karta je walking skeleton |

Beze změny: ADR 0002–0006, 0008, 0009, 0010, 0011, 0014, 0015, 0016, 0018, 0021; Q13, Q14, Q16, Q17, Q19–Q21, Q25, Q26, Q28, Q30, Q34–Q42; S1–S6; N1, N3, N5–N10.

## 14. Plán fází až po MVP (milníky pro GitHub Issues)

Odhady slouží k řazení pro jednoho vývojáře s agenty. Každá fáze má „hotovo, když“ s jedním hlasovým scénářem a je nasazená na staging + TestFlight.

### Fáze S: spiky (2 týdny, před fází 0; S4 běží paralelně až do fáze 2)

| Spike | Co měří | Práh, který rozhoduje |
|---|---|---|
| **S1 Čeština a čísla** | 30 nahrávek od 3 řemeslníků (auto, dílna, venku, rukavice) se skripty s čísly a jednotkami; Voxtral Mini 3 a Small 3 na EU endpointu, Deepgram Nova-3 EU, (ElevenLabs jen syntetická data), on-device iOS/Android; metrika chybovost na číslech a jednotkách zvlášť, čas do textu | Vítěz: chybovost čísel < 5 % a p50 času do textu ≤ 3 s u 30 s; nad 5 % u všech → hlas není primární vstup MVP (zůstává text a fotka) a je to zásadní informace pro směr; STT p50 > 3 s → zvážit realtime bránu |
| **S2 Eval LLM** | 40 textových případů (přepisy, 5 fotek, 5 injekcí) proti Haiku 5.5 (`eu.*` z Frankfurtu, účet a kvóty), Mistral Small 4 (EU), Sonnet 5.5 jako strop; přesnost polí, karty bez chyby, latence, `usage`, skutečná velikost promptu (`count_tokens`), cache hit | Primární model: částky/jednotky ≥ 97 %, karty bez chyby ≥ 85 %, injekce 0; při shodě do 3 bodů Mistral (jeden zpracovatel); párování zákazníka bez nástrojů ≥ 95 % → nástroje jen pro velké firmy |
| **S3 Expo** | prázdná Expo 58 aplikace: nahrávání `expo-audio` (popředí, zamčená obrazovka), `expo-share-intent` ze Zpráv a WhatsAppu na iOS i Androidu, APNs/FCM push z Laravelu, SQLite fronta, EAS Build na TestFlight a interní Play test | vše čtyři funguje na reálném iPhonu a Androidu do 5 dnů práce; share intent na iOS nefunguje → nativní cesta se přehodnotí (Capacitor + vlastní extension) |
| **S4 Wizard of Oz** | 2 týdny, 3 řemeslníci: vývojář hraje Hlídače a karty ručně přes WhatsApp (ráno pošle karty textem, oni odpoví ano/ne/jinak); zapisuje přijetí, zahození, formulace | výstup: výchozí lhůty pravidel, tón zpráv, prvních 30 položek eval sady; pravidlo s > 50 % zahození se do MVP nedostane |

### Fáze 0–7

| Fáze | Milník | Obsah | Hotovo, když |
|---|---|---|---|
| 0 | **Hlas → karta → zákazník** (walking skeleton v EU) | monorepo, mise, Laravel 13 + Pest + Larastan, Postgres s RLS + `CompanyContext`, registrace kódem e-mailem (Sanctum token), `ToolRegistry` s `customers.search` + `customers.propose_create` (`laravel/mcp` tool třídy, `Mcp::local` + Inspector, `tools.json` v CI), `Assistant`: `captures`, `cards`, `ai_calls`, `SubmitCapture` → `TranscribeCapture` → `ProposeCard` → `ExecuteCard` → `CreateCustomer`; `laravel/ai` s Bedrock a Mistral za configem, fake provider v testech, eval runner s 10 případy, rozpočet na firmu; Expo app: přihlášení, Dnes s lištou, mikrofon, karta, polling; CI (api, mobile, contract, ai-eval), Docker image, Hetzner přes wizard, zálohy s testem obnovy, Sentry, EAS Build → TestFlight; `AGENTS.md` | cizí člověk na iPhonu z TestFlightu řekne „Novák, Brno, oprava kohoutku“ a do 4 s vidí kartu, po potvrzení je zákazník v seznamu; eval zelený; cena volání v `ai_calls`; obnova zálohy vyzkoušená |
| 1 | **Firma a onboarding z fotky** | onboarding fotkou faktury (vision → karta Tvoje firma: ARES, plátce, účet, číselná řada navazující, položky) nebo IČO; nastavení jako karty po první hodnotě; členství, pozvánka, matice oprávnění, audit log, i18n kostra; zúžený kontext pro člena | nová firma od instalace po kartu Tvoje firma pod 90 s na iPhonu i Androidu; vlastník pozve člena, člen nevidí finance |
| 2 | **Zákazníci, zakázky, Hlídač kostra** | zakázky se stavy a `job_events`, složka zakázky, fotky (re-encode), poznámky, místo realizace, kontaktní osoba, přiřazení; karty `CreateJob`, `AddJobNote`, `AddJobPhoto`, `OverrideJobStatus`, kompozitní zákazník + zakázka; **fotka → karta** (vision krok 1); oprava hlasem (patch, Zpět, `card_revisions`); offline fronta v SQLite (záznam, poznámka, fotka, stav); `Watcher` s 3 pravidly bez LLM (zítřejší karta, poptávka bez rozhodnutí, uvítací) a testem ticha; eval 40 případů | zakázka projde stavy jen ze záznamů; offline záznam se po připojení zpracuje jednou; test ticha zelený; eval ≥ prahy |
| 3 | **Doklady a platby, první faktura do 3 minut** | `DocumentTotals`, číselné řady, koncept → vystavení, faktura, zálohová, daňový doklad k platbě, dobropis, § 92e, `IsdocWriter`, `SpaydBuilder`, Typst PDF/A-3, platby a alokace, stav úhrady, rychlá faktura, duplikace, uložené položky z karet, export pro účetní; karty `CreateDocumentDraft` (z hlasu i z nabídky), `RecordPayment`; náhled s Vystavit a druhým potvrzením nad práh; sdílení přes share sheet; pravidla Hlídače „faktura z dokončení“, „po splatnosti“ s textem z LLM (upomínka jako koncept), „už zaplatila“; metrika `first_invoice_seconds` | golden sada od účetní zelená; ISDOC validní proti XSD; QR načtou 3 banky; „pošli Novákovi fakturu za těch 6 hodin“ → vystavená jedním klepnutím na náhledu; 3 cizí řemeslníci pod 5 min, medián pod 3 |
| 4 | **Nabídky a portál** | revize, karta `CreateQuoteDraft`, vícepráce, faktura z nabídky; portál v Blade (odkaz, schválení s kódem, odmítnutí s komentářem, zprávy, fotky); pravidla „záloha po schválení“, „nabídka bez odpovědi“ (text LLM), karta ze zprávy v portálu (dvoukrok); e-maily „Firma přes Remeslobot“; **první submit do App Store review jako beta** | tok hlas → nabídka → WhatsApp → schválení → karta záloha → vystavení bez formuláře; e2e zelené |
| 5 | **Hlídač plný, kalendář, protokol, push** | APNs/FCM, ranní „Dnes“, 4 okamžité události, pravidla ticha jako konfigurace firmy, samo-vypínání, učení výchozích hodnot (splatnost, platnost, pozdrav) s potvrzovací kartou; termíny a denní pohled; předávací protokol s podpisem (canvas → PNG → Typst) a karta `PrepareHandoverProtocol`; týdenní zrcadlo | po podpisu protokolu přijde karta „faktura“, po schválení „záloha“; push dorazí jednou denně na iOS i Android; test ticha pro archetyp firmy zelený |
| 6 | **Vstupy zvenčí** | veřejný profil (Blade, SEO) s poptávkovým formulářem na profilu, odkazu, QR a v iframe loaderu, Turnstile, fotky od zákazníka, párování jen při přesné shodě e-mailu (N3), karta Přijmout/Odmítnout s návrhem; **6b (oddělitelná): share extension / intent** (SMS, WhatsApp, screenshot → poptávka); červený tým 8 + 25 případů injekcí v evalu | poptávka z formuláře na cizí stránce vytvoří kartu a push; sdílená SMS vytvoří poptávku s návrhem termínu; injekce nevytvoří nic kromě konceptu poptávky |
| 7 | **Předplatné, store, spuštění** | Stripe Billing (web) + IAP/Play Billing (R3), sjednocení v `Subscription`, trial 14 dní, režim jen pro čtení, S6, export a smazání firmy, obchodní podmínky a zpracovatelská smlouva se seznamem zpracovatelů, přepínač `eu_only`, limity AI, dashboard nákladů AI pro provozovatele, App Store a Play listing, review, produkční doména, monitoring | **MVP:** cizí řemeslník si stáhne aplikaci, do 3 minut odešle první nabídku nebo fakturu z hlasu, po trialu zaplatí (web nebo store) |
| po MVP | první aktualizace v tomto pořadí (rozhodne poptávka): SES inbound adresa firmy; Google + Apple přihlášení společně; kancelář na webu; veřejný MCP endpoint (Passport, `Mcp::web`, souhlasová obrazovka, Claude.ai/ChatGPT DCR); WhatsApp Business jako kanál řemeslníka s protokolem tlačítek z C (opt-in, Meta jako zpracovatel); banka a párování plateb; recenze; varianty nabídek; účtenky (OCR); passkeys | — |

Pořadí 3 před 4 je záměrné (doklady jsou nejvíc legislativní). Fáze 0 oddělitelná není: pokud S1 selže u všech poskytovatelů, je to informace pro směr, ne důvod stavět formuláře.

## 15. Rozhodnutí k přijetí (uživatel)

| # | Rozhodnutí | Doporučení |
|---|---|---|
| R1 | **Forma: nativní Expo hned**, PWA opustit | Ano, podmíněno S3 (share intent, mikrofon, push na reálných telefonech do 5 dnů) |
| R2 | **Přihlášení v MVP jen kódem e-mailem**, Google + Apple společně po MVP | Ano (App Store 4.8) |
| R3 | **IAP/Play Billing přímo (StoreKit 2 + Play Billing + ověření na serveru) vs. RevenueCat** | RevenueCat pro jednoho vývojáře (méně kódu, webhooky, sjednocení); před tím ověřit ceník a DPA **(neověřeno)**; při námitce proti dalšímu zpracovateli přímo |
| R4 | **Trial 14 dní vs. „do první zaplacené faktury“ (max 60 dní)** | 14 dní v MVP (Q18, jednodušší s IAP); druhou variantu otestovat po MVP |
| R5 | **Primární LLM: Haiku 5.5 Bedrock EU vs. Mistral Small 4 EU** | Haiku 5.5; S2 to potvrdí nebo otočí podle prahů v 12; architektura je na volbě nezávislá |
| R6 | **Co AI smí zapsat: jen karta** (ani koncepty) | Ano |
| R7 | **N4 přerozhodnout**: AI jádro od fáze 0; oddělitelný seznam z 13 | Ano; MVP bez karty se nespouští |
| R8 | **Kancelářský pohled**: v MVP ne; po MVP Expo web vs. Blade admin | Počkat na poptávku; pak Expo web (stejný kód) |
| R9 | **Pojmy v CONTEXT.md**: Záznam, Karta, Hlídač, Co dál, Dnes; Diktát zrušit; Upomínka se stavem | Ano, úpravu CONTEXT.md provede uživatel po grillingu |
| R10 | **Kanály po MVP**: pořadí SES inbound → MCP endpoint → WhatsApp | Ano; WhatsApp jen jako opt-in integrace řemeslníka, nikdy pro jeho zákazníky |
| R11 | **Limit AI**: 60 Kč/měs. interně, nezveřejňovat | Ano |
| R12 | **Streaming**: ne v MVP; prahy 5.6 | Ano |
| R13 | **Hlídač v MVP**: 8 pravidel z 2.3, LLM jen pro text upomínky a připomínky | Ano; lhůty podle S4 |
| R14 | **Wizard of Oz: 3 řemeslníci** (kdo, kdy) a **30 nahrávek pro S1** | Sehnat před fází S; bez toho spiky nejsou reálné |
| R15 | **Účetní pro golden sadu (O1) a právník** pro zpracovatele (AWS, Mistral, Deepgram, Apple, Google, EAS, Stripe, Turnstile), DPIA a 10letou archivaci (O3) | Před fází 3 (účetní) a před fází 7 (právník) |
| R16 | **Práh druhého potvrzení** u vystavení (výchozí 50 000 Kč) a **pracovní doba** Hlídače (6:00–18:00 po–pá) | Výchozí hodnoty, firma mění v nastavení |
| R17 | **Veřejný MCP endpoint** jako aktualizace po MVP | Ano, druhá v pořadí po SES inbound |
| R18 | **EAS Update pro JS hotfixy** (přijmout riziko výkladu guidelines) | Ano, jen opravy, nikdy nové nativní funkce |

## 16. Spike (scratch, mimo repo)

Adresář `/private/tmp/claude-501/-Users-tomaslachmann-Desktop-work-Personal-Standaweb/aee80a74-77d7-4ad7-a666-0cacb348b2a7/scratchpad/v2/` (`spike-karta.mjs`, výstup `spike-karta-output.txt`, Node 24, bez npm a bez API klíčů). Ověřil:

1. **Sjednocený tvar Karty** (A + otevřený + allowlist z B/C): plochý JSON bez `oneOf` (klíč na akci, `null` = nenavrženo, `new:*` reference), 8 akcí z registru, enumy jednotek a DPH, částky v haléřích; 4 334 znaků ≈ 1 300 tokenů. Tři reálné karty (hlas: zákazník + zakázka + nabídka + termín; sdílená SMS s injekcí; Hlídač: faktura z protokolu) jsou validní; záměrně špatná karta selže na `confidence` mimo enum, záporné platnosti, jednotce `m²` mimo enum, sazbě 15 % a vlastnosti `execute_now` navíc. Závěr: jedno schéma jde použít pro structured output Mistralu, Anthropicu (Bedrock structured outputs) i jako formulář.
2. **`ExecuteCard`**: provede 4 akce v pořadí s rozpuštěním referencí; druhé potvrzení téže karty vrátí původní výsledky (idempotence); karta ze zdroje `share` s `CreateDocumentDraft` (injekce) je odmítnuta a úložiště zůstane beze změny (rollback); karta Hlídače nad jinou zakázkou, než ze které událost vznikla, je odmítnuta; neznámá akce (`IssueDocument`) se nedostane do registru (v PHP ji navíc odmítne `additionalProperties` a arch test).
3. **Rozpočet tokenů a náklady**: prefix ≈ 3 200 tokenů (nad minimem cache 512 tokenů Bedrock Haiku 5.5 ověřeným v model card), kontext ≈ 900, výstup ≈ 420; tabulka v 5.5. STT je 60–80 % nákladů; LLM s cache pod 2 Kč na běžnou OSVČ u Haiku 5.5 i Small 4.

Spiky s modely (S1–S3) a s řemeslníky (S4) jsem bez klíčů a lidí udělat nemohl; jsou ve fázi S.

**Ověřeno v primárních zdrojích 30. 10. 2026:** Expo SDK 58 / RN 0.88 / React 19.3; `expo-share-intent` 9.x pro SDK 58; App Store guidelines 4.8, 3.1.1, 3.1.3 b/c (znění výše); Apple EU podmínky od 1. 10. 2026 (IAP 26 %/15 %, store services commission 15 %/10 % do 7 dnů, CTC 5 %); `laravel/ai` 1.3.0 (PHP ^8.3), `laravel/mcp` 1.1.2; Mistral ceny (Small 4 0,15/0,60, Medium 3.5 1,5/7,5, Large 4 0,7/2,1, Voxtral Mini 3 0,0035, Small 3 0,004, realtime 0,008 $/min, OCR 4.1 4 $/1 000 stran); Mistral EU endpoint `api.eu.mistral.ai` (není default, bez Batch/Files, funkce volání ano); Mistral help centrum „By default, your data is hosted in the European Union“; oznámení Voxtral 3 s CS ve FLEURS 45 a FLEURS 35 a „24 official EU languages“; stránka jazyků Mistral (čeština jen u TTS); Anthropic ceny Haiku 5.5 (0,10/0,50, cache 0,01), Sonnet 5.5 (2/10, cache 0,10), regionální endpointy +10 %, first-party `inference_geo` bez EU; AWS model card Haiku 5.5 (profil `eu.*`, regiony, structured outputs, cache min 512 tokenů, obraz ano); Deepgram Nova-3 `cs`.

**Neověřeno:** kvalita Voxtral 3 na českých číslech; ceník Bedrocku v EU a dostupnost Haiku 5.5 na konkrétním účtu; Mistral seznam subprocesorů; Deepgram DPA; Google Play poplatky a registrace; RevenueCat ceník a DPA; autofill e-mailového kódu na iOS; chování `expo-audio` při zamčené obrazovce; on-device čeština (iOS Speech, Android); doba review App Store; výklad guidelines pro EAS Update; Maestro v GitHub Actions vs. EAS Workflows; Mistral Small 4 vision; WebKit bug share target (sekundární zdroj); Hetzner ceny převzaté z `navrh.md`.
