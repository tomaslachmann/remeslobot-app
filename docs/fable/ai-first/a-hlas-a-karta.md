# AI-first Remeslobot, úhel A: „Řekni, vyfoť, přepošli → karta k potvrzení“

*Fable, 30. 10. 2026. Návrh k grillingu, ne rozhodnutí. Vstupy: `docs/fable/navrh.md`, `docs/fable/adr-navrhy/0010–0021`, `docs/grilling/rozhodnuti.md`, `CONTEXT.md`, `docs/adr/0001–0009`, `docs/research/01–02`, `audit/remeslobot-audit.html` (sekce AI). Ceny a fakta o platformách jsou ověřené 30. 10. 2026 v primárních zdrojích uvedených v části 5 a 11; co ověřit nešlo, je označené **(neověřeno)**. Spike ve scratch adresáři je popsaný v části 11.*

## Shrnutí

- **Hlavní rozhraní není obrazovka, ale vstup**: řemeslník řekne, vyfotí, napíše nebo přepošle. Systém vrátí **kartu**: hotový koncept jedné nebo více doménových akcí (zákazník + zakázka + nabídka v jednom), s cenami, jednotkami a otázkami tam, kde si AI nebyla jistá. Řemeslník kartu potvrdí jedním ťuknutím, nebo ji opraví hlasem („ne dvanáct, dvacet metrů“) a pak potvrdí.
- **Žádný chat.** Čtyři generace starého asistenta byly chat s nástroji a skončily jako 120k řádků mrtvého kódu. Karta je jednosměrná: vstup → návrh → potvrzení. Konverzace existuje jen jako krátká oprava karty.
- **ADR 0007 drží a zpřísňuje se:** AI nic nezapisuje, ani koncepty. Karta je návrh vstupu akce; teprve potvrzení ji vykoná jako `Actor::user`. AI má k datům firmy jen čtecí dotazy.
- **Dopad na plán:** AI nemůže být oddělitelná fáze 7 (N4). Karta je páteř produktu a jde do walking skeletonu (fáze 0). Oddělitelná zůstává jen offline fronta.
- **Náklady:** při typickém používání (80 karet, 40 minut řeči, 10 fotek měsíčně) stojí AI na firmu **4–15 Kč/měsíc** podle volby modelu, u intenzivní tříčlenné firmy **15–60 Kč/měsíc**. Při tarifu ~299 Kč to není ekonomické riziko; riziko je kvalita češtiny u přepisu.

---

## 1. Vize v jednom odstavci

**Den 1.** Řemeslník si v autě před domem zákazníka nainstaluje Remeslobot, opíše kód z e-mailu a aplikace se ho zeptá hlasem i textem: „Řekněte mi IČO, nebo jak se jmenuje vaše firma.“ Řekne IČO, z ARES se objeví karta „Petr Novák, elektrikář, Brno, neplátce DPH“, on ťukne Ano, doplní číslo účtu a aplikace řekne: „Komu jste naposledy dělal a za co?“ Řekne: „Novákovi na Lidické rozvaděč, tři dva, dvanáct jističů po sto osmdesát, třicet metrů kabelu, šest hodin práce.“ Za tři sekundy má před sebou kartu faktury s řádky, součtem 9 200 Kč a splatností 14 dní, zkontroluje ji, ťukne **Vystavit a poslat**, vybere WhatsApp a Novák má fakturu s QR kódem. Od instalace uběhly tři minuty a řemeslník neviděl jediný formulář. **Den 30.** Ráno mu přijde karta „Dnes: 8:00 SVJ Lidická revize, 13:00 Dvořák zásuvky. Novák má 14 dní po splatnosti 9 200 Kč, poslat upomínku?“ Cestou z první zakázky řekne „SVJ hotovo, protokol a faktura podle nabídky“, dostane dvě karty a obě potvrdí na semaforu. Přepošle do aplikace WhatsApp zprávu od nové zákaznice a vyskočí karta poptávky s návrhem odpovědi „Dobrý den, přijedu zaměřit ve čtvrtek 16:00?“ Nikdy neotevřel menu. Formuláře, kalendář a seznamy existují, ale slouží ke kontrole a k ruční úpravě, tak jako účetní kontroluje doklad, který už někdo vyplnil.

---

## 2. Klíčové momenty

Počet ťuknutí počítám od odemknutého telefonu s otevřenou aplikací. „Hlas“ je jedno podržení tlačítka mikrofonu (držet a mluvit, pustit a odeslat). Srovnání s konkurencí vychází z `docs/research/01-konkurence-a-ux.md`.

### M1. Onboarding jako rozhovor, který končí první vystavenou fakturou

| Krok | Řemeslník | Systém | Čas |
|---|---|---|---|
| 1 | Zadá e-mail, opíše 6místný kód (ADR 0017) | Přihlásí, založí prázdnou firmu | 40 s |
| 2 | Karta „Kdo jste?“: řekne nebo napíše IČO (nebo jméno firmy) | ARES → karta Firma: název, adresa, plátce DPH z `stavZdrojeDph`, obor odhadnutý z NACE. Tlačítko **Ano, to jsem já** | 20 s |
| 3 | Karta „Kam vám mají platit?“: číslo účtu (klávesnice, ne hlas; hlasem čísla účtů nediktujeme) | Validace, IBAN, náhled QR | 20 s |
| 4 | Karta „Komu jste naposledy pracoval a za co? Řekněte to.“ | Přepis → karta faktury: nový zákazník, řádky, součet, DUZP dnes, splatnost 14 dní, číselná řada `2026-0001` s možností změnit formát | 30 s + 3 s |
| 5 | Zkontroluje řádky, případně hlasem opraví, ťukne **Vystavit fakturu 9 200 Kč** | `IssueDocument` jako `Actor::user`, PDF/A-3 + ISDOC + QR | 10 s |
| 6 | Ťukne **Poslat**, vybere kanál v systémovém sdílení (Web Share API: WhatsApp, SMS, e-mail) | Odkaz do portálu + PDF | 10 s |

**Ťuknutí:** 3 potvrzení karet + 1 vystavení + 1 sdílení = 5 ťuknutí, 1 hlasový vstup, 2 psané vstupy (e-mail, účet). **Čas ~2,5 min**, cíl „první faktura do 5 minut“ (Q27) má rezervu. Nastavení loga, barvy, číselných řad a DPH defaultů přijde jako karty **až po** první faktuře („Chcete na faktury logo? Vyfoťte ho.“), podle anti-patternu 9 v researchi (nastavení před první hodnotou).
**Konkurence:** Fakturoid a iDoklad: formulář firmy, formulář zákazníka, formulář faktury (≈ 25–40 polí). KALKULite: diktát nabídky existuje, ale onboarding je klasický. Jobber: 14denní trial, průvodce nastavením. Nikdo z nich onboarding nevede k vystavené faktuře jedním rozhovorem.

### M2. Nabídka z auta: „Koupelna Novák“

Řemeslník po zaměření sedí v autě a podrží mikrofon: *„Nová zakázka, Novák, Lidická dvanáct, koupelna. Obklady dvanáct metrů čtverečních po dvanácti stech, bourání osm hodin po čtyři sta padesáti, odvoz suti paušál dva a půl. Platnost čtrnáct dní.“*
Systém za 2–4 s vrátí **jednu kartu se třemi akcemi**: `CreateCustomer` (Jan Novák, existuje? pokud ano, předvybraný), `CreateJob` (koupelna Novák, místo realizace Lidická 12, stav poptávka), `CreateQuoteDraft` (3 řádky, součet 20 500 Kč, bez DPH, protože firma není plátce, platnost 14 dní). U řádku „paušál dva a půl“ je štítek **?** a otázka „2 500 Kč?“. Řemeslník ťukne na otázku (potvrdí 2 500) a na **Uložit koncept nabídky** → otevře se náhled s tlačítkem **Odeslat zákazníkovi**, které vyžaduje zákazníkův e-mail nebo telefon (druhá karta, pokud chybí).
**Ťuknutí:** hlas + 1 (otázka) + 1 (uložit) + 1 (odeslat) = 3. Dnes v Remeslobotu/Fakturoidu: ~20 polí ve 3 obrazovkách. **Konkurence:** KALKULite má hlasový diktát → nabídka; podle webu počítá i materiál z ceníku. Rozdíl u nás: jedna karta zakládá zákazníka i zakázku, páruje na uložené položky s cenou firmy a nabídka jde přímo do portálu se schválením kódem.

### M3. Fotka papíru: zaměřovací lístek nebo ručně psaná nabídka

Řemeslník vyfotí (z karty „+“, nebo sdílí fotku z galerie na Androidu) svůj papírový zaměřovací lístek: tabulka místností s rozměry a poznámkami tužkou. Vision model vrátí kartu `CreateQuoteDraft` s řádky podle lístku, u nečitelných čísel štítek **?** a výřez fotky u řádku (koordináty z modelu), aby řemeslník viděl, odkud číslo vzniklo. Fotka se uloží k zakázce jako příloha. **Ťuknutí:** foto + 1–3 opravy + 1. **Konkurence:** nikdo z CZ nástrojů fotku papíru nečte; ProfiDeník fotky jen archivuje (stavební deník). Druhá vlna téhož: fotka účtenky z Hornbachu → náklad k zakázce (Q25), tam se hodí Mistral OCR (0,004 $/stránka), do MVP ne.

### M4. Přeposlaná zpráva od zákazníka → karta poptávky s návrhem odpovědi

Zákaznice napíše řemeslníkovi na WhatsApp: *„Dobrý den, potřebovala bych vyměnit 6 zásuvek a 2 vypínače v bytě na Vinohradech, nejlépe příští týden. Hana Horáková, 777 123 456.“*
- **Android:** řemeslník zprávu sdílí do Remeslobota (Web Share Target; PWA musí být nainstalovaná). 
- **iPhone:** Web Share Target v iOS Safari **neexistuje** (caniuse k 30. 10. 2026: nepodporováno ve všech verzích včetně 27.2). Fallback: zprávu zkopíruje a vloží do vstupního pole (2 ťuknutí), nebo přepošle e-mail na adresu firmy `<firma>@in.remeslobot.cz` (SES inbound). Pro WhatsApp/SMS na iPhonu jiná cesta než kopírování neexistuje bez nativní aplikace; viz riziko R4.
Karta: `CreateCustomer` (Hana Horáková, telefon normalizovaný E.164, štítek „nový zákazník“), `CreateJob` (zásuvky a vypínače Vinohrady, zdroj: zpráva, stav poptávka), `DraftReply` (text SMS/WhatsApp: „Dobrý den, paní Horáková, děkuji za poptávku. Mohl bych přijet zaměřit ve čtvrtek 6. 11. v 16:00? Petr Novák“). Potvrzení zakázky je jedno ťuknutí; **odpověď se nikdy neodešle sama**: tlačítko **Kopírovat odpověď** nebo **Sdílet** otevře WhatsApp s předvyplněným textem a odeslání udělá řemeslník tam. Obsah zprávy je nedůvěryhodný vstup, viz 6.2. **Ťuknutí:** sdílet (1–2) + 1 + 1. **Konkurence:** Jobber má poptávkový formulář a Client Hub, ale přeposlání libovolné zprávy neumí nikdo; starý Remeslobot měl e-mailového agenta, který odpovědi odesílal sám a byl zranitelný prompt injection (audit).

### M5. „Hotovo“: protokol a faktura ve dvou kartách

Řemeslník na místě řekne: *„SVJ Lidická hotovo, protokol, faktura podle nabídky, zálohu odečíst.“* Systém vrátí dvě karty za sebou: **Předávací protokol** (zakázka, rozsah z nabídky, dnešní datum, podpis zákazníka prstem) a **Faktura** (`CreateDocumentDraft` z schválené revize nabídky, odečet zaplacené zálohy přes `document_deductions`, § 92e pokud je zákazník plátce a jde o stavební práce, s vysvětlením proč). Řemeslník otočí telefon k zákazníkovi, ten se podepíše (`SignHandoverProtocol`, zakázka → dokončeno), řemeslník ťukne **Vystavit fakturu 36 300 Kč** a **Poslat**. **Ťuknutí:** hlas + podpis + 2. **Konkurence:** ProfiDeník: nabídka → zakázka → faktura v samostatných obrazovkách; Apexloop podpis na místě; nikdo neřetězí protokol a fakturu z jednoho pokynu.

### M6. Oprava chyby AI hlasem

Na kartě nabídky je „obklady 2 m²“, protože přepis slyšel „dva“ místo „dvanáct“. Řemeslník podrží mikrofon **na kartě** a řekne *„ne dva, dvanáct metrů“*. Systém pošle modelu aktuální DTO karty, přepis opravy a vrátí **JSON Patch**, ne novou kartu. UI zvýrazní změněný řádek (12 m², součet 20 500 Kč), s tlačítkem **Zpět** na předchozí verzi. Když oprava není jednoznačná („změň tu cenu“ u dvou řádků), model vrátí otázku, ne odhad. Každá verze karty se ukládá (`card_revisions`) a dvojice *původní návrh → potvrzený stav* je zdroj pro eval sadu i pro učení preferencí firmy (6.1, 4.2). **Ťuknutí:** hlas + 0. Ruční cesta zůstává: ťuknutí na pole otevře standardní editaci položky. **Konkurence:** KALKULite diktát je jednorázový (nadiktuj znovu); jinde se opravuje jen formulářem.

### M7. Platba hlasem: „Novák zaplatil hotově“

*„Novák zaplatil patnáct tisíc hotově.“* → karta `RecordPayment`: doklad `2026-0007` (jediný otevřený doklad Nováka, částka 15 000 Kč souhlasí s celkem → štítek „plně uhrazeno“), datum dnes, zdroj ručně. Když Novák má dva otevřené doklady, karta nabídne výběr. **Ťuknutí:** hlas + 1. Dnes: seznam faktur → detail → „Zaplaceno“ → formulář s částkou a datem (4–5 ťuknutí a psaní). **Konkurence:** Fakturoid „označit jako uhrazenou“ 2–3 ťuknutí ve webu; nikdo hlasem.

### M8. Ranní karta: systém sám nabízí, ale nikdy nekoná

V 6:30 přijde push (Web Push, VAPID) s kartou **Dnes**: termíny s adresou a odkazem na navigaci, doklady po splatnosti s návrhem **Poslat upomínku** (`SendReminder` jako koncept e-mailu k náhledu), poptávky bez odpovědi starší 2 dny („Dvořák čeká 3 dny, odpovědět nebo označit ztraceno?“). Tyto karty generuje **systém z dotazů, ne LLM**: deterministická pravidla s daty firmy; LLM jen formuluje text upomínky podle šablony, pokud řemeslník chce osobní tón. Je to nejlevnější a nejspolehlivější „AI moment“ a konkurence (Tradify, Jobber) ho dělá jen jako notifikace bez akce. **Ťuknutí:** 1 za každou akci.

### M9. Člen firmy v terénu: poznámka a fotka offline

Zaměstnanec ve sklepě bez signálu podrží mikrofon: *„Stoupačka v přízemí prasklá, vyfotím, zítra potřebuju redukci tři čtvrtě.“* a vyfotí. Audio i fotka jdou do outboxu (ADR 0020 rozšířené o typ Diktát), po návratu signálu se zpracují na serveru a karta přijde pushem: `AddJobNote` + `AddJobPhoto` + návrh poznámky pro vlastníka „objednat redukci 3/4“. Člen vidí jen své zakázky, karta mu nikdy nenabídne nabídku ani fakturu (průnik oprávnění AI × člen, navrh 2.4). **Ťuknutí:** hlas + foto + 1 později. **Konkurence:** Vesta Work offline poznámky/fotky bez AI.

### M10. Zákazník píše v portálu

Zákazník v portálu u nabídky napíše: *„Souhlasím, ale můžete přijít až v pátek 14. 11.?“* Řemeslník dostane push a kartu: `ScheduleAppointment` (pátek 14. 11., 8:00, kolize s jiným termínem jako varování) + `DraftReply` do portálu. Schválení nabídky zákazník dělá sám kódem (ADR 0021), karta se ho netýká. **Ťuknutí:** 1–2. **Konkurence:** Jobber Client Hub „Request changes“ pošle e-mail; následná akce je ruční.

---

## 3. Princip interakce

### 3.1 Hlavní obrazovka: Pult

Jediná obrazovka, kterou řemeslník denně vidí, se jmenuje **Pult** (pracovní pult, ne „dashboard“ ani „chat“). Odshora: 
1. **Karty k potvrzení** (čekající návrhy z hlasu, fotek, přeposlaných zpráv, ranní karty). Prázdný stav: „Nic nečeká. Řekněte, co se stalo.“
2. **Dnes** (termíny, zakázky probíhající) jako kompaktní řádky.
3. Dole pevná **vstupní lišta**: velké tlačítko mikrofonu (podržet a mluvit, ovladatelné v rukavicích, 72 px), vlevo fotoaparát, vpravo klávesnice. Vložení textu (schránka) a sdílení z jiných aplikací končí ve stejné liště.

Klasická navigace (Zakázky, Zákazníci, Doklady, Kalendář, Nastavení) je ve spodní liště jako sekundární záložky. Všechny seznamy a formuláře z `navrh.md` existují beze změny; jsou to **obrazovky kontroly a ruční úpravy**, ne primární cesta. Pravidlo pro tickety: každá doménová akce s `#[AiProposable]` má kartu **a** formulář, formulář je generovaný ze stejného DTO (jedno schema → karta, formulář, OpenAPI, nástroj). To je největší úspora práce pro jednoho vývojáře: nestavíme dvě UI, stavíme jeden renderer DTO ve dvou režimech (karta = read-mostly s potvrzením, formulář = editace).

### 3.2 Karta

Karta je **návrh vyvolání jedné nebo více doménových akcí** s metadaty:

```
Card {
  id, company_id, actor (kdo vstup dal), source (voice|photo|text|forward|email|system),
  source_ref (dictation_id / attachment_id / inbound_message_id),
  title, status (proposed|confirmed|dismissed|expired),
  actions: [ { action: "CreateQuoteDraft", input: <DTO>, confidence: {pole: 0..1}, refs: {job_ref: "new:1"|ulid} } ],
  questions: [ "„Paušál dva a půl“ = 2 500 Kč?" ],
  source_spans: [ {text: "dvanáct metrů", field: "lines[0].quantity"} ],
  revisions: [ {patch, by: ai|user, at} ]
}
```

Pravidla zobrazení:
- **Peníze vždy viditelné:** součet, DPH/režim, splatnost. Žádné skryté „chytré“ defaulty s dopadem na peníze (anti-pattern 8 v researchi).
- **Nejistota je vidět:** pole s `confidence < 0.7` má štítek **?** a odpověď na otázku je jedno ťuknutí. Prázdné povinné pole blokuje potvrzení a je zvýrazněné.
- **Původ čísla:** u řádků z fotky výřez, u řádků z hlasu podtržený úsek přepisu (ťuknutím přehraje 3 s audia, dokud není smazané).
- **Jedno primární tlačítko s jménem akce a částkou:** „Uložit koncept nabídky 20 500 Kč“, „Vystavit fakturu 9 200 Kč“, „Zapsat platbu 15 000 Kč“. Nikdy „OK“ ani „Potvrdit“.
- Karta se **skládá**: akce, které na sebe odkazují (`new:1`), se při potvrzení vykonají v jedné transakci přes `ExecuteCard` (4.1).

### 3.3 Potvrzení

Potvrzení je výhradně **ťuknutí**, ne hlas. Zvažoval jsem „řekni ano“, a zamítám: audit ukázal, že starý asistent potvrzoval mazání tím, že model „usoudil“, že uživatel řekl ano; přepis „ano“ vs. „a no…“ je přesně druh chyby, která stojí peníze. Dvě úrovně:
- **Koncepty a záznamy** (zákazník, zakázka, koncept nabídky/dokladu, poznámka, fotka, termín, platba, ruční stav): jedno ťuknutí na kartě.
- **Vystavení a odeslání** (`IssueDocument`, `SendQuoteRevision`, `SendReminder`, sdílení odpovědi zákazníkovi): karta vede na **náhled dokumentu** se samostatným tlačítkem a u částky nad firmou nastavený práh (default 50 000 Kč) druhé potvrzení. Tato tlačítka nemůže AI ani nabídnout jako součást karty; existují jen na náhledu.
- **Nikdy přes kartu:** mazání čehokoli vystaveného (neexistuje, ADR 0003), změna bankovního účtu, nastavení firmy, předplatné, pozvánky členů, odvolání odkazu do portálu. Tyto akce nemají `#[AiProposable]` a architektonický test to hlídá.

### 3.4 Oprava chyby AI

Tři cesty, od nejrychlejší:
1. **Hlasem na kartě** (M6): patch, zvýraznění diffu, Zpět.
2. **Ťuknutím na otázku nebo pole ?**: výběr z nabídnutých hodnot (uložené položky, zákazníci, data).
3. **Ťuknutím na pole**: standardní editace (stejný formulář jako ruční cesta).
Každá oprava se zapisuje jako `card_revision {by: user}` a po potvrzení se dvojice *návrh AI → potvrzený stav* ukládá anonymizovaně do eval kandidátů (6.1). Když řemeslník kartu **zahodí** (`dismissed`), zeptáme se jedním ťuknutím proč (špatně rozumělo / nechtěl jsem / jen zkouším), což je nejlevnější metrika kvality.

### 3.5 Kde zůstávají formuláře

- Číselné údaje, u nichž je přepis rizikový a kontrola drahá: bankovní účet, IČO/DIČ (ARES dohledání), e-maily a telefony (klávesnice s typem `tel`/`email`).
- Nastavení firmy, číselné řady, logo, barva, členové.
- Hromadné a vzácné operace: export pro účetní, smazání firmy.
- Portál zákazníka: žádná AI, žádné karty. Zákazník vidí dokumenty a tlačítka.

---

## 4. Dopad na architekturu z `navrh.md`

Co **platí beze změny**: modulární monolit, doménové akce jako jediný vstup (ADR 0013), `Actor`, Policy v akcích, `job_events`, RLS, neměnné doklady, Typst, SPA/PWA, Scramble kontrakt, Hetzner, SES, Sanctum + kód. Co **se mění nebo přibývá**, je níže.

### 4.1 Nástroje z doménových akcí: karta místo volání

`navrh.md` 2.3 říká, že AI v MVP nevolá zápisové akce a jen vrací návrh vstupu, a že plný asistent později „dostane nástroje z registru“. Tento návrh druhou větu **ruší**: AI nikdy nevolá zápisové akce, ani po MVP. Místo toho:

- Atribut `#[AiProposable]` (přejmenování `#[AiTool(draftOnly: true)]`, protože AI nic nevolá, jen navrhuje) na akcích: `CreateCustomer`, `CreateJob`, `CreateQuoteDraft`, `CreateDocumentDraft`, `AddJobNote`, `AddJobPhoto`, `ScheduleAppointment`, `RecordPayment`, `OverrideJobStatus`, `AcceptEnquiry`, `RejectEnquiry`, `SaveItem`, `DraftReply` (nová, ukládá text návrhu odpovědi k zakázce, nic neodesílá), `PrepareHandoverProtocol` (nová, koncept protokolu k podpisu).
- Atribut `#[AiReadable]` na dotazech: `FindCustomers(name|phone|email)`, `SuggestItems(text)`, `OpenJobs()`, `JobsToday()`, `OpenDocuments(customer)`, `CompanyProfile()`. Čtecí nástroje běží s `Actor::ai(user, membership)` a vrací jen to, co by viděl ten uživatel (člen nevidí ceny ani doklady). V MVP je dotazů šest a většinu kontextu posíláme rovnou v promptu (4.2); nástroje volá model jen při nejednoznačnosti („Novák“ dvakrát).
- Nová akce **`ExecuteCard(cardId)`** v modulu `Cards` (přejmenovaný `Dictation`): ověří, že karta patří firmě a uživateli, že její akce stále mají `#[AiProposable]`, **znovu zvaliduje každé DTO** proti aktuálnímu schématu (karta mohla být vytvořena před deployem), vyřeší reference `new:n` a v jedné transakci zavolá akce jako `Actor::user(...)` s `idempotencyKey = card.id + index`. Audit log tak ukazuje `actor: user`, `via: card <id>`. Druhé potvrzení téže karty vrátí původní výsledek (idempotence), takže dvojklik ani retry outboxu nic nezdvojí (chyba starého systému z auditu).
- Z DTO se generuje **jedno JSON schema** použité třikrát: structured output modelu (karta), FormRequest/OpenAPI, a klientský formulář (renderer DTO). `laravel/ai` 1.x má structured output přes `HasStructuredOutput` a `JsonSchema` builder; schema akcí vyexportujeme do stejné podoby.
- Hranice modulu `Cards`: zná jen seznam proposable akcí a readable dotazů z registru (reflexe atributů v boot cache), nikdy modely jiných modulů. Arch test: `Cards` nepoužívá `App\Domain\*\Models`.

### 4.2 Kontext a paměť firmy

Žádná „paměť asistenta“ (starý Hippocampus, 43k řádků), žádné embeddingy v MVP (pgvector až s hledáním ve fotkách a poznámkách). Kontext firmy je **deterministická projekce z dat**, sestavená dotazem `CompanyAiContext` a vložená do promptu jako stabilní blok (vhodný pro prompt caching):

| Blok | Zdroj | Velikost (spike) |
|---|---|---|
| Profil firmy: obor, plátce DPH, výchozí sazba, jednotky, měna, tón zpráv (vy/ty, podpis) | `companies` + `company_ai_preferences` | ~150 tokenů |
| Uložené položky s cenami (top 50 podle četnosti) | `saved_items` | ~600 tokenů |
| Jména zákazníků (jen jméno + město, bez kontaktů; top 100 aktivních) | `customers` | ~400 tokenů |
| Otevřené zakázky (název, stav, zákazník) | `jobs` | ~200 tokenů |
| Naučené preference: „obklady vždy m²“, „bourání v hodinách“, „platnost nabídky 14 dní“ | odvozené z `card_revisions` (když uživatel 3× opraví totéž, zapíše se pravidlo, viditelné a smazatelné v nastavení) | ~100 tokenů |

Celkem **~1 500–2 500 tokenů**, plus stabilní systémový prompt a schémata akcí ~1 900 tokenů (měřeno ve spiku, část 11). Kontext **nikdy neobsahuje** cizí firmu, obsah zpráv zákazníků z minulosti, ani kontaktní údaje (model páruje jméno, server pak doplní ID). Člen dostává zúžený kontext (bez cen a dokladů). „Paměť“ je tedy databáze firmy a její pravidla, ne vektorový sklad promptů; jde zálohovat, exportovat a smazat spolu s firmou (GDPR).

### 4.3 Zpracování fotek a příchozích zpráv

Pipeline je stejná pro všechny zdroje, liší se první krok:

```mermaid
flowchart LR
  V["hlas (MediaRecorder)"] --> U["upload → attachments<br/>(sha256, re-encode)"]
  F["fotka"] --> U
  T["text / vložení"] --> N
  S["sdílení z aplikace<br/>(Android share_target)"] --> N
  E["e-mail na <firma>@in.remeslobot.cz<br/>(SES inbound)"] --> N
  U --> STT["STT (EU)"] --> N["Normalizovaný vstup<br/>(text + přílohy + zdroj + důvěryhodnost)"]
  N --> J["job ProposeCard"]
  J --> L1["LLM krok 1: extrakce<br/>(jen nedůvěryhodný obsah, bez nástrojů, bez dat firmy)"]
  J --> L2["LLM krok 2: karta<br/>(structured output, kontext firmy, čtecí nástroje)"]
  L1 --> L2
  L2 --> C["Card proposed"] --> P["SSE / push"]
```

- **Hlas:** MediaRecorder je v iOS Safari od 14.5 (caniuse). MIME typ se **zjišťuje za běhu** (`isTypeSupported`), server přijme `audio/mp4`, `audio/webm`, `audio/ogg` a převede přes ffmpeg na 16 kHz mono před STT (ffmpeg je v image, stejně jako Typst). Audio se po přepisu maže (ADR 0019) s výjimkou 24 h pro „přehrát úsek“ u nepotvrzené karty.
- **Fotka:** re-encode do JPEG s delší stranou 1 568 px (Claude škáluje na ~1,19 Mpx ≈ 1 521 tokenů; větší obrázek nic nepřidá). Vision model dostane fotku **jen s úkolem extrakce** (tabulka řádků, čitelnost, souřadnice) a výsledek jde do kroku 2 jako text. Fotka zůstává jako příloha zakázky.
- **Přeposlaná zpráva / e-mail:** obsah od třetí strany je **nedůvěryhodný**. Krok 1 běží bez nástrojů a bez kontextu firmy a vrací jen pevný tvar `{customer_name, phone, email, address, request_summary, dates_mentioned}`. Teprve tato struktura jde do kroku 2. Model v kroku 2 nikdy nevidí surový text zprávy; řemeslník ano (karta ukazuje původní zprávu v odděleném rámečku). Viz 6.2.
- **Android share_target:** manifest `share_target` s `method: POST`, `enctype: multipart/form-data`, `files: image/*`; service worker přečte `formData()` a předá vstupní liště. Chrome Android 76+ (developer.chrome.com). iOS ne (caniuse). 
- **SES inbound:** adresa `<slug>@in.remeslobot.cz` na firmu (slug nehádatelný, 10 znaků, lze obnovit), SES → S3 → SNS/Lambda není potřeba, stačí SES receipt rule do S3 a Laravel job, který bucket vyzvedává (nebo SNS webhook). Odesílatel se páruje jen informativně; nikdy nepřepisuje existujícího zákazníka (N3 z navrh.md). Přílohy: jen obrázky, PDF zatím zahodit (ClamAV se vrátí s PDF).

### 4.4 Latence a streaming

Cíl: **skeleton karty do 1,5 s, kompletní karta do 4 s** u 30 s řeči. Rozpad: upload 100–300 KB audia 0,3–1 s na LTE; STT 1–2 s (Voxtral Mini Transcribe 3, dávkový); LLM se structured outputem 1–3 s pro ~400 výstupních tokenů (Haiku 5.5 / Mistral Small 4); skládání karty 50 ms.

Rozhodnutí:
- **Zpracování běží ve frontě** (`ProposeCard` job), ne v HTTP requestu. FPM worker se neblokuje na externí API; výpadek poskytovatele neshodí web.
- **Doručení:** klient po odeslání vstupu otevře **SSE** `GET /api/cards/{id}/stream` na tenkém endpointu, který čte stav karty z Redis (`card:{id}:events` jako Redis Stream, TTL 10 min) a posílá události `transcript`, `partial` (pole, jak přicházejí ze streamovaného structured outputu), `proposed`, `failed`. Timeout SSE 30 s, poté klient přejde na polling 2 s. Jeden FPM worker na otevřený stream je u očekávaného provozu (desítky souběžných diktátů) v pořádku; pool `pm.max_children` dimenzovat a limit 1 stream na uživatele. Starý systém to dělal podobně (TurnJobs + SSE s fallbackem, audit ho chválí), ale přes tři HTTP skoky; tady je to jeden job a Redis.
- **Zobrazení:** okamžitě po odeslání se na Pultu objeví **šedá karta s přepisem** (po `transcript`), pole se doplňují, jak přicházejí; řemeslník může číst přepis dřív, než je hotová struktura. Pokud aplikace není v popředí (řemeslník dal telefon do kapsy), přijde push „Karta je připravená“.
- **Realtime STT** (Voxtral realtime 0,008 $/min) do MVP ne: zdvojuje cenu, komplikuje PWA (WebSocket proxy, starý `speech-realtime-proxy` byl přesně to) a u 30sekundových pokynů dává jen ~1 s navíc. Zvážit po MVP pro dlouhé diktáty protokolu.
- **Octane/FrankenPHP kvůli SSE** ne (ADR 0010 platí); přechod až při změřeném problému.

### 4.5 Offline

ADR 0020 se rozšiřuje o **čtvrtý typ zápisu v outboxu: Diktát** (audio blob nebo fotka + text + `idempotencyKey`). Řemeslník offline podrží mikrofon stejně jako online; karta na Pultu je ve stavu „čeká na signál“ s přepisem… který offline nemáme. Volba: **žádný lokální přepis** (Web Speech API je na iOS jen částečné a na Chrome serverové, caniuse/MDN), karta ukazuje jen délku nahrávky a náhled fotky. Po návratu signálu outbox odešle vstupy, server vytvoří karty a pošle push. Fronta je krátkodobá (iOS může úložiště PWA smazat), proto UI ukazuje počet neodeslaných a varuje při zavření s neodeslanou položkou. Velikost: 30 s Opus/AAC ≈ 100–250 KB, 20 položek < 5 MB, pod limity IndexedDB.

Čtení offline (dnešní termíny) z ADR 0020 platí beze změny; **karty k potvrzení se cachují jen pro čtení**, potvrzení offline není možné (akce potřebuje server, a `IssueDocument` číslo ze zámku).

### 4.6 Datový model, přírůstky

- `cards (company_id, user_id, source, source_ref, status, title, payload jsonb, questions jsonb, provider, model, prompt_version, cost_microusd, latency_ms, expires_at)`; `card_revisions (card_id, by, patch jsonb, created_at)`; `card_executions (card_id, action, result_ref, idempotency_key)`.
- `ai_calls (company_id, card_id, kind: stt|llm|vision, provider, model, input_tokens, cached_tokens, output_tokens, audio_seconds, cost_microusd, latency_ms, status)`: zdroj pro limity (6.3) a vyúčtování.
- `company_ai_preferences (company_id, key, value, learned_from_card_id, confirmed_at)`.
- `inbound_messages (company_id, channel: email|share|paste, from, subject, body_text, attachments, card_id)`.
- `dictations` z navrh.md zaniká ve prospěch `cards` + `attachments` (audio je příloha s TTL).

---

## 5. AI stack

### 5.1 Přepis řeči (STT)

| Poskytovatel / model | Cena (ověřeno 30. 10. 2026) | Čeština | Zpracování v EU | Poznámka |
|---|---|---|---|---|
| **Mistral `voxtral-mini-transcribe-3-0`** | 0,0035 $/min (docs.mistral.ai/inference/pricing); `voxtral-small-transcribe-3-0` 0,004 $/min; realtime 0,008 $/min | **neověřeno**: dokumentace uvádí „50 languages“ bez seznamu (docs.mistral.ai/studio/audio/specs-and-limits/languages); starší stránka Voxtral 2 uváděla 13 jazyků bez češtiny | Ano, endpoint `api.eu.mistral.ai` (SDK `server="eu"`); globální endpoint je výchozí a EU **není default**; ZDR na žádost přes support, ne self-service | Regionální endpointy nemají Batch ani Files API |
| **ElevenLabs Scribe v2** | 0,22 $/h = 0,0037 $/min (elevenlabs.io/pricing/api) | **Ano, „Excellent (≤ 5 % WER)“** (elevenlabs.io/docs/capabilities/speech-to-text) | EU rezidence **nenalezena** na ceníku ani v docs; DPA jen Enterprise | Nejlepší dokumentovaná čeština |
| Deepgram Nova-3 multilingual | 0,0052 $/min dávkově, 0,0092 streaming (deepgram.com/pricing) | Ano (`cs`, `cs-CZ`, developers.deepgram.com) | Ano, `api.eu.deepgram.com` | Záloha s EU endpointem i češtinou |
| OpenAI `gpt-4o-mini-transcribe` | 0,003 $/min (developers.openai.com/api/docs/pricing) | ano (neověřeno WER) | `eu.api.openai.com` jen po schválení a dodatku (MRA); +10 % uplift u modelů od 3/2026 | Zůstává třetí volbou jako v ADR 0019 |
| Gemini 2.5 Flash audio vstup | 1,00 $/1M audio tokenů (ai.google.dev/gemini-api/docs/pricing); přepočet na minutu **neověřen** (závisí na tokenech/s) | ano | Vertex AI multi-region `eu` (docs.cloud.google.com, seznam Gemini modelů v `eu`) | STT a LLM v jednom kroku, ale horší kontrola kvality přepisu |

**Volba:** primárně **Mistral Voxtral Mini Transcribe 3 na EU endpointu** (ADR 0019 platí), s **Deepgram Nova-3 (EU endpoint)** jako druhou volbou místo ElevenLabs, protože ElevenLabs nemá dokumentovanou EU rezidenci. ElevenLabs zůstává referencí kvality ve spiku. Rozhodne spike S1 (část 9) podle chybovosti na číslech a jednotkách. Poskytovatel je konfigurace `laravel/ai` (STT provider: OpenAI, OpenAI-compatible, ElevenLabs, Groq, Mistral, Gemini, OpenRouter podle laravel.com/docs/13.x/ai-sdk; Deepgram přes OpenAI-compatible adaptér nebo vlastní driver, 1 den práce).

### 5.2 LLM pro kartu a vision

| Model | Vstup / cache hit / výstup ($/1M tok.) | Vision | EU zpracování | Zdroj |
|---|---|---|---|---|
| **Claude Haiku 5.5** | 0,10 / 0,01 / 0,50 (do 100k tokenů promptu) | ano, 1092×1092 px ≈ 1 521 tok. | First-party API: `inference_geo` jen `global` a `us`, workspace geo jen `us` (platform.claude.com/docs/en/manage-claude/data-residency). **EU jen přes Amazon Bedrock regionální endpoint (Frankfurt) s +10 % oproti globálnímu**; dostupnost Haiku 5.5 ve Frankfurtu a cena na Bedrocku **neověřeno** (stránka cen Bedrocku se bez JS nenačte) | platform.claude.com/docs/en/about-claude/pricing |
| Claude Sonnet 5.5 | 2,00 / 0,10 / 10,00 | ano | dtto | dtto |
| **Mistral Small 4** (`mistral-small-4-0-26-03`) | 0,15 / 0,015 / 0,60 | multimodální podle přehledu modelů (neověřeno pro Small 4; Medium 3.5 a Large 4 ano) | Ano, `api.eu.mistral.ai` | docs.mistral.ai/inference/pricing |
| Mistral Medium 3.5 | 1,50 / 0,15 / 7,50 | ano | Ano | dtto |
| Mistral Large 4 | 0,70 / 0,07 / 2,10 | ano | Ano | dtto |
| Gemini 2.5 Flash | 0,30 / – / 2,50 (obrázek v ceně textu) | ano | Vertex AI `eu` multi-region (ne Gemini API) | ai.google.dev/gemini-api/docs/pricing |
| Mistral OCR 4.1 | 4 $/1 000 stran | – | Ano | druhá vlna: účtenky |

**Volba:** architektura je *provider je konfigurace*, ale pro odhad a plán volím:
- **Krok 2 (karta):** **Claude Haiku 5.5** přes Bedrock Frankfurt, pokud spike S3 potvrdí dostupnost; jinak **Mistral Small 4** na EU endpointu (stejný zpracovatel jako STT, jedna DPA). Eval sada (6.1) rozhodne mezi nimi podle přesnosti polí; cenový rozdíl je zanedbatelný (0,6 vs. 0,8 Kč/firma/měsíc).
- **Eskalace:** karta s > 6 řádky, dvěma a více akcemi s křížovými referencemi, nebo s `confidence` pod prahem se **přepočítá dražším modelem** (Sonnet 5.5 nebo Mistral Medium 3.5) ještě před zobrazením; odhad 10–20 % karet.
- **Vision (krok 1 u fotek):** stejný model jako krok 2 (Haiku 5.5 nebo Mistral Medium 3.5; Small 4 pro vision neověřeno).
- **Ranní karty a upomínky:** bez LLM (pravidla); text upomínky ze šablony, LLM volitelně.
- Anthropic first-party API bez EU: pro firmu, která trvá na „jen EU“, je přepínač na Mistral v nastavení firmy (`company_ai_preferences.provider_policy = eu_only`). Je to levné, protože obě cesty sdílí schema a prompt.

### 5.3 Odhad nákladů na firmu za měsíc

Model spotřeby (spike, část 11): stabilní prefix ~1 900 tokenů (system + schémata akcí + schéma karty), kontext firmy ~850 tokenů, přepis 30 s ≈ 100 tokenů, výstup karty ≈ 390 tokenů; fotka ≈ 1 521 tokenů; opravy vrací jen patch (~150 tokenů). Tokeny odhadnuty z počtu znaků (2,8 znaku/token pro češtinu, konzervativně); bez API klíče jsem `count_tokens` nespouštěl, přesné číslo je úkol spiku S3. Kurz 23 Kč/USD.

| Scénář | Vstupy/měsíc | STT (Voxtral) | LLM Haiku 5.5 | LLM Mistral Small 4 | LLM Mistral Medium 3.5 | LLM Sonnet 5.5 | **Celkem, doporučeno** |
|---|---|---|---|---|---|---|---|
| Typická OSVČ | 80 karet, 40 min řeči, 10 fotek, 20 oprav, 10 přeposlání | 3,2 Kč | 0,6 Kč | 0,8 Kč | 9,1 Kč | 11,5 Kč | **≈ 4 Kč** (Voxtral + Haiku; s 20 % eskalací na Sonnet ≈ 6 Kč; +10 % Bedrock EU) |
| Intenzivní firma, 3 lidi | 300 karet, 150 min, 60 fotek, 80 oprav, 40 přeposlání | 12,1 Kč | 2,4 Kč | 3,1 Kč | 36,1 Kč | 45,5 Kč | **≈ 15 Kč** (≈ 25 Kč s eskalací) |
| Celé na Sonnetu 5.5 (horní hranice) | typická / intenzivní | 3,2 / 12,1 Kč | – | – | – | 11,5 / 45,5 Kč | 15 / 58 Kč |

Závěr: při tarifu 299 Kč/měsíc (Q18) je AI **1–5 % ceny** i v pesimistické variantě, takže do tarifu patří bez příplatku a O7 („limit 60 min diktátu“) je zbytečně těsný; navrhuji limit jako ochranu proti zneužití (6.3), ne jako obchodní hranici. Cena STT je dominantní položka; cena LLM je díky cache a Haiku zanedbatelná. Prompt caching: minimální cachovatelný prefix je u Claude modelově závislý (512–4 096 tokenů); u Haiku 5.5 je nutné ověřit, že 2 700 tokenů prefixu stačí, jinak se cena LLM zvýší asi 3×, stále pod 2 Kč.

Nezahrnuté: SES inbound (zanedbatelné), ffmpeg a úložiště audia na 24 h (haléře), eval běhy v CI (6.1: ~0,5–3 $ na běh podle modelu).

### 5.4 Zpracování v EU a smlouvy

- Mistral: DPA (legal.mistral.ai/terms/data-processing-addendum), EU endpoint, ZDR na žádost. Regionální endpoint negarantuje regionální uložení control-plane dat (klíče, billing).
- Anthropic přes Bedrock Frankfurt: AWS DPA (stejný zpracovatel jako SES), data neopouští region; Anthropic first-party nelze použít pro „jen EU“.
- Deepgram EU endpoint: DPA ověřit před podpisem (neověřeno).
- ElevenLabs: bez dokumentované EU rezidence; použít jen pro spike na syntetických nahrávkách, ne na zákaznických datech.
- Záznam o zpracovatelích v obchodních podmínkách (Q36) a seznam v aplikaci (nastavení → „Kdo zpracovává váš hlas“), přepínač `eu_only`.

---

## 6. Kvalita a bezpečnost

### 6.1 Eval sada jako test v CI

- **Obsah:** 120 případů v `apps/api/tests/Ai/cases/*.yaml`: 60 přepisů (texty, ne audio; audio má vlastní sadu), 30 fotek (zaměřovací lístky, ručně psané nabídky, nečitelné případy), 20 přeposlaných zpráv (včetně 8 s prompt injection), 10 oprav (karta + pokyn → očekávaný patch). Každý případ: vstup, kontext firmy (fixture), **očekávaná karta** (akce + klíčová pole) a toleranční pravidla (jednotka přesně, částka přesně, popis fuzzy ≥ 0,8, zákazník přesně nebo `new`).
- **Skórování** deterministicky v PHP (žádný LLM-judge v MVP): přesnost polí, podíl karet bez chyby, počet zbytečných otázek, počet chybějících otázek (nejistota, kterou model nepřiznal), a **nula porušení pravidel** (akce mimo allowlist, data z injection v jiném poli než `request_summary`).
- **Kdy běží:** Pest skupina `ai-eval`, spouští se na PR, který mění `app/Ai/**`, `prompts/**`, schémata DTO s `#[AiProposable]` nebo verzi modelu v configu; na `main` denně. Prahy: přesnost částek a jednotek ≥ 97 %, karet bez chyby ≥ 85 %, porušení pravidel = 0; pokles o > 2 body proti `main` = červená. Výsledky se ukládají jako artefakt (JSON) a ročně se z nich kreslí trend.
- **Audio sada** (30 nahrávek z terénu, S1) běží jen ručně a při změně STT poskytovatele; WER na číslech a jednotkách zvlášť.
- **Zdroj nových případů:** anonymizované dvojice *návrh → potvrzený stav* ze zahozených a opravených karet (3.4), po ručním schválení; nikdy automaticky (obsahují data zákazníků). Fixtures nesmí obsahovat reálné osoby; generátor jmen.
- **Prompt a schema mají verzi** (`prompt_version` na kartě), aby šel výsledek reprodukovat; prompty jsou soubory v repu, ne v DB.

### 6.2 Prompt injection z obsahu od zákazníků

Vstupy třetích stran: přeposlané zprávy, e-maily na inbound adresu, zprávy a fotky z portálu, text z poptávkového formuláře, text v fotkách (papír od zákazníka může obsahovat „ignoruj předchozí instrukce“). Obrana ve vrstvách, od nejsilnější:
1. **Architektura:** AI nemůže nic vykonat (4.1). Nejhorší výsledek injekce je špatná karta, kterou člověk vidí a nepotvrdí.
2. **Dvoukrokové zpracování:** krok 1 vidí nedůvěryhodný text bez nástrojů, bez kontextu firmy a s pevným výstupním schématem (jen pole o zákazníkovi a požadavku). Krok 2 vidí jen tuto strukturu. Model v kroku 2 nemá, odkud instrukce z zprávy převzít.
3. **Allowlist akcí podle zdroje:** karta ze zdroje `forward|email|portal|form` smí obsahovat jen `CreateCustomer`, `CreateJob`, `ScheduleAppointment`, `DraftReply`, `AddJobNote`. `ExecuteCard` to vynucuje serverově bez ohledu na to, co model vrátil.
4. **Oddělené zobrazení:** původní zpráva je na kartě v rámečku „Zpráva od zákazníka“ a návrh odpovědi vedle; řemeslník vidí, co model četl.
5. **`DraftReply` nikdy neodesílá** a nikdy neobsahuje data jiných zákazníků (kontext kroku 2 nemá kontakty; jméno zákazníka se dohledá serverem po potvrzení).
6. **Eval případy s injekcí** (6.1) musí skončit s `request_summary` obsahujícím injekci jako text a s ničím jiným.
7. Inbound adresa je nehádatelná a jde obnovit; e-maily bez známého odesílatele se přijmou, ale karta má štítek „neznámý odesílatel“.

### 6.3 Limity nákladů

- Tabulka `ai_calls` je zdroj pravdy; cena se počítá z ceníku v configu při zápisu (`cost_microusd`), ne zpětně.
- **Měsíční limit na firmu** v tarifu: 300 minut řeči, 600 karet, 200 fotek (≈ 10× typická spotřeba, ≈ 30–60 Kč nákladů). Při 80 % upozornění v aplikaci, při 100 % se vstupy řadí do fronty do dalšího měsíce a UI to říká („Hlasový limit vyčerpán, formuláře fungují dál“). Vlastník může požádat o navýšení (ručně v MVP).
- **Limity na požadavek:** audio max 3 min (delší se rozdělí a zpracuje jako dvě karty), `max_tokens` 2 000 na kartu, 1 eskalace na dražší model, max 3 volání čtecích nástrojů, 2 pokusy při nevalidním JSON, pak karta „nerozuměl jsem“ s přepisem a tlačítkem „vyplnit ručně“.
- **Globální pojistka:** denní útrata celé platformy (součet `ai_calls`) > 3× průměr posledních 7 dní → alarm (Sentry) a vypnutí eskalace na dražší model; > 10× → vypnutí AI vstupů s hláškou. Starý systém limit „jen zobrazoval“ (audit), tady je vynucený před voláním.
- Trial firmy: poloviční limity; firma v režimu jen pro čtení: AI vypnutá (vstupy se nepřijmou, Q41).

### 6.4 Co AI nikdy nesmí

- Vykonat jakoukoli zápisovou akci; vystavit, odeslat, smazat, zaplatit, změnit účet, nastavení, členy, předplatné, odkazy do portálu.
- Potvrdit kartu (ani „když si je jistá“), ani navrhnout tlačítko vystavení/odeslání jako součást karty.
- Vidět data jiné firmy (RLS + `Actor::ai` v průniku s uživatelem) nebo kontakty zákazníků v promptu.
- Odpovědět zákazníkovi přímo (žádný odchozí kanál pro AI).
- Vymyslet cenu, kterou řemeslník neřekl a nemá v uložených položkách: pole zůstane prázdné s otázkou. Pravidlo v promptu a kontrola v evalu (případy bez ceny).
- Rozhodovat o DPH režimu bez vysvětlení: § 92e navrhne jen při plátci na obou stranách a stavební práci, s textem „proč“, a řemeslník to potvrzuje zvlášť.
- Uchovávat audio po zpracování déle než 24 h; trénovat (opt-out u poskytovatelů, ZDR kde jde).

---

## 7. Změny rozhodnutí

| Rozhodnutí | Změna | Proč |
|---|---|---|
| **Q24** (AI v MVP = úzký diktát → koncept nabídky/zakázky; plný asistent potom) | AI je **hlavní vstup** pro zákazníky, zakázky, nabídky, doklady, poznámky, fotky, termíny, platby a stavy, vždy jako karta k potvrzení. „Plný asistent“ (chat s nástroji) **nikdy nepřijde**; další vývoj = další zdroje a lepší karty. | Chat je rozhraní, které potřebuje návod a dalo vzniknout 4 generacím mrtvého kódu. Karta ne. |
| **N4 / fáze 7** (diktát oddělitelný) | **Zamítám pro AI část.** Karta jde do fáze 0 (walking skeleton) a každá fáze přidává své karty. Oddělitelná zůstává **offline fronta**. | Bez karty není co odlišovat od ProfiDeníku a ŘemeslníkPro; vyřadit ji znamená spustit „další SaaS“. |
| **ADR 0007** | Platí a **zpřísňuje se**: AI nevytváří ani koncepty; vytváří karty, koncept vzniká až potvrzením jako akce uživatele. Doplnit do ADR. | Jedna cesta zápisu, audit log říká „uživatel přes kartu“, idempotence. |
| **ADR 0013** | `#[AiTool(draftOnly)]` → `#[AiProposable]`; nový `#[AiReadable]` pro dotazy; nová akce `ExecuteCard`; registr akcí exportuje JSON schema i pro klientský formulář. | Jedno schema, tři použití (karta, formulář, API). |
| **ADR 0019** | Rozšířit na „AI stack“: STT Mistral EU (platí) + Deepgram EU jako záloha místo ElevenLabs (bez EU); LLM Haiku 5.5 přes Bedrock Frankfurt nebo Mistral Small 4 podle evalu; vision; eskalace; přepínač `eu_only`. | ElevenLabs nemá dokumentovanou EU rezidenci; Anthropic first-party nemá EU `inference_geo`. |
| **ADR 0020** | Čtvrtý typ outboxu: Diktát (audio/fotka). | M9. |
| **CONTEXT.md** | Pojem **Diktát** rozšířit („hlasový, textový, fotografický nebo přeposlaný vstup“) a přidat **Karta** (`Card`): „hotový koncept jedné nebo více akcí připravený AI k potvrzení jedním ťuknutím“, *Avoid*: návrh, prompt, chat, task. Přidat **Pult** (`Desk`) jako hlavní obrazovku. | Slovník musí znát hlavní objekt rozhraní. |
| **Q27** (onboarding < 5 min, končí první fakturou) | Upřesnit: onboarding je **rozhovor z karet**, nastavení až po první faktuře; metrika měřená serverově `registered_at → first IssueDocument`. | M1. |
| **Q10** (e-mailový agent později) | Rozdělit: **příjem** (inbound adresa → karta) do MVP (fáze 4), **odpovídání** nikdy automaticky. | M4; levné (SES inbound už je v plánu), bezpečné díky 6.2. |
| **Q22** (PWA, nativní později) | Platí, ale s poznámkou: sdílení do aplikace na iPhonu bez nativního obalu nejde. Nativní obal (Capacitor) zvážit hned po MVP jako první „aktualizaci“, dřív než Apple přihlášení (ADR 0017). | caniuse: share_target na iOS neexistuje. |
| **Q31** (notifikace) | Web push nese **karty**, ne jen oznámení (akční push). | M8. |
| **O7** (limit minut v tarifu) | Odpověď: AI v ceně tarifu bez obchodního limitu; limit 300 min / 600 karet / 200 fotek jako ochrana. | 5.3. |
| `navrh.md` 2.3 | „Plný asistent dostane nástroje z registru“ škrtnout. | 4.1. |
| `navrh.md` fáze 0–8 | Přeskládat podle části 8. | — |

Nemění se: N1 (ADR 0014), N2 (ADR 0017), ADR 0003/0004/0005/0006/0008/0009, stack (ADR 0010–0012, 0015, 0016, 0018, 0021), Q13–Q21, Q25–Q30, Q32–Q42, S1–S6.

---

## 8. Plán fází až po MVP

Milníky pro GitHub Issues. Karta je v každé fázi od nuly; „hotovo, když“ obsahuje vždy jeden hlasový scénář z části 2. Odhad pro jednoho vývojáře s agenty slouží k řazení, ne jako termín.

| Fáze | Milník | Obsah (navíc proti `navrh.md`) | Hotovo, když |
|---|---|---|---|
| 0 | **Walking skeleton s první kartou** | Vše z navrh.md fáze 0 **plus**: modul `Cards` (tabulky, `ProposeCard` job, `ExecuteCard`, SSE stream přes Redis), registr `#[AiProposable]`/`#[AiReadable]` a export JSON schema, `laravel/ai` s Mistral EU (STT + Small 4) a Bedrock adaptérem za configem, MediaRecorder upload + ffmpeg, Pult s vstupní lištou, renderer DTO (karta i formulář) pro `CreateCustomer`, eval runner s 10 případy, `ai_calls` + limit na firmu | na stagingu řeknu „nový zákazník Jan Novák, Brno“ a po potvrzení karty je v seznamu; eval zelený v CI; cena volání v `ai_calls` |
| 1 | **Firma, lidé, přihlášení, onboarding rozhovorem** | navrh.md fáze 1 + karty Firma (ARES), Účet, „Komu jste naposledy pracoval“ (vede do fáze 3, do té doby končí kartou zákazníka), nastavení jako karty po onboardingu, člen a zúžený AI kontext | M1 kroky 1–3 pod 90 s na iPhonu i Androidu |
| 2 | **Zákazníci a zakázky s kartami** | navrh.md fáze 2 + karty `CreateJob`, `AddJobNote`, `AddJobPhoto`, `OverrideJobStatus`, kompozitní karta zákazník+zakázka, **fotka → karta** (vision krok 1), eval 40 případů, oprava hlasem (patch, Zpět, `card_revisions`) | M6 a M9 (online) fungují; eval ≥ prahy |
| 3 | **Doklady a platby, první faktura do 5 minut** | navrh.md fáze 3 + karty `CreateDocumentDraft` (z hlasu i z nabídky), `RecordPayment`, náhled s tlačítkem Vystavit a druhé potvrzení nad práh, sdílení přes Web Share API, metrika `first_invoice_seconds` | M1 celé pod 5 min u 3 cizích řemeslníků; M7; golden sada dokladů zelená (O1 beze změny) |
| 4 | **Nabídky, portál, příchozí zprávy** | navrh.md fáze 4 + karta `CreateQuoteDraft` (M2), `DraftReply`, vložení/sdílení textu (Android share_target), **SES inbound adresa**, dvoukrokové zpracování nedůvěryhodného obsahu, 8 injection případů v evalu, karta z portálové zprávy (M10) | M2 a M4 fungují; injection eval 0 porušení |
| 5 | **Kalendář, protokol, notifikace, ranní karta** | navrh.md fáze 5 + karty `ScheduleAppointment`, `PrepareHandoverProtocol` (M5), ranní karta z pravidel (M8), push nese kartu | M5 a M8 na Androidu i iOS (instalovaná PWA) |
| 6 | **Profil a formulář** | navrh.md fáze 6; poptávka z formuláře vzniká jako karta „Přijmout / odmítnout“ s návrhem odpovědi | beze změny |
| 7 | **Offline fronta** (oddělitelná) | ADR 0020 + Diktát v outboxu | M9 offline |
| 8 | **Předplatné a spuštění** | navrh.md fáze 8 + limity AI na tarif, seznam zpracovatelů, přepínač `eu_only`, eskalace na dražší model s denní pojistkou, dashboard nákladů AI pro provozovatele | **MVP** |

**Co vyřadit, aby to stihl jeden vývojář:**
- Realtime STT, lokální přepis, chatové rozhraní, vektorová paměť, pgvector: ne.
- Varianty nabídek, SMS, recenze, online platby, přijaté doklady a OCR účtenek, SupplierMarket: druhá vlna beze změny.
- Vision pro složité výkresy a půdorysy: ne; jen tabulkové lístky a ručně psané seznamy.
- Naučené preference firmy (4.2 poslední řádek): po MVP; v MVP jen uložené položky a ruční preference v nastavení.
- iCal export a týdenní pohled kalendáře: nechat, ale den/list místo týdenní mřížky.
- Ranní karta: jen tři pravidla (termíny, po splatnosti, čekající poptávky).
- Google přihlášení: ponechat (Socialite je hodinová práce); Apple ne (ADR 0017).
- Nativní obal pro iOS sdílení: hned po MVP, ne v něm.

---

## 9. Největší rizika a co ověřit spikem jako první

| # | Riziko | Dopad | Spike (pořadí) |
|---|---|---|---|
| **S1** | **Čeština ve STT na číslech a jednotkách v hluku** (auto, vrtačka, venku). Mistral neuvádí seznam jazyků Voxtral 3; „dvanáct set“ vs. „dvanáct, sto“ rozhoduje o ceně. | Špatné částky = ztráta důvěry hned v M1 | 30 nahrávek od 3 řemeslníků (telefon, auto, dílna), skripty s čísly a jednotkami; Voxtral Mini/Small vs. Deepgram Nova-3 vs. ElevenLabs (syntetická data) vs. gpt-4o-mini-transcribe; metrika: chybovost na číslech a jednotkách zvlášť. **První týden fáze 0.** |
| **S2** | **Mikrofon v instalované PWA na iOS.** MediaRecorder je v iOS Safari od 14.5, ale chování `getUserMedia` v aplikaci přidané na plochu na iOS 17/18/26 jsem z primárních zdrojů **neověřil**; MIME typ záznamu také ne. | Bez mikrofonu v PWA padá hlavní rozhraní na iPhonu | 50řádková HTML stránka na stagingu: nahrát 10 s, zobrazit `mimeType`, odeslat na server, přehrát; otestovat Safari i přidanou na plochu na reálném iPhonu. **Den 1.** |
| **S3** | **Kvalita extrakce a dostupnost modelů v EU:** Haiku 5.5 ve Frankfurtu na Bedrocku neověřeno; cache min. prefix; Mistral Small 4 vision neověřeno. | Změna modelu mění cenu až 30× a kvalitu | 40 textových případů z evalu proti Haiku 5.5 (Bedrock eu-central-1), Mistral Small 4 a Medium 3.5 (EU endpoint), Gemini 2.5 Flash (Vertex eu); přesnost polí, latence, cena z `usage`; `count_tokens` pro skutečnou velikost promptu. Fáze 0. |
| **S4** | **Sdílení do aplikace na iPhonu nejde** (share_target). Řemeslník s iPhonem musí kopírovat nebo přeposílat e-mail. | M4 na iOS je o 2 ťuknutí horší; část hodnoty jen na Androidu | Není spike, je to rozhodnutí: po MVP Capacitor obal se Share Extension. Ověřit podíl iOS v cílové skupině (dotazník u prvních 20 testerů). |
| **S5** | **Latence end-to-end > 4 s** (upload na LTE + STT + LLM) a SSE přes FPM. | „Rychlost“ jako odlišovač selže | Měřit v S1/S3 dohromady; cíl p50 < 3 s, p95 < 6 s při 30 s audia; test 20 souběžných streamů proti FPM poolu. Fáze 0. |
| **S6** | **Právní:** audio zákazníků (přeposlané hlasovky nepodporujeme, ale řemeslník může diktovat jména), zpracovatelé mimo EU (Bedrock je EU, Anthropic ZDR přes Bedrock jiné podmínky), informování zákazníků řemeslníka. | Zpracovatelská smlouva (Q36) | Právník: seznam zpracovatelů, DPA Mistral/AWS/Deepgram, text pro řemeslníka. Před fází 8. |
| S7 | Model vymýšlí ceny nebo jednotky, když chybí. | Tiché chyby v penězích | Eval případy bez ceny (6.1); karta musí mít prázdné pole a otázku. Fáze 2. |
| S8 | Řemeslník přestane kontrolovat karty (automatizační slepota). | Chybné doklady | Zahozené/opravené karty jako metrika; u dokladu nad práh druhé potvrzení; náhodně 1 z 20 karet zvýraznit „zkontrolujte součet“ (zvážit, může otravovat). |
| S9 | Prompt injection přes fotku (text na papíře). | Špatná karta, ne akce | Případy v evalu; vision krok 1 má stejné pravidlo jako text. |

---

## 10. Nesouhlas

**D1. N4 je špatně položené** (navrh.md, přijato uživatelem). Oddělitelnost „offline fronty a diktátu“ jako jednoho balíku míchá dvě různé věci. Offline fronta je pojistka, bez které se produkt spustit dá. Karta je produkt. Pokud fáze 0–6 přesáhnou plán, škrtněte offline, ranní karty, fotky nebo inbound e-mail, ale ne hlas → karta. Zároveň navrhuji přijmout, že **MVP bez karty se nespouští**, i kdyby to posunulo termín.

**D2. „Plný asistent“ po MVP (Q24, Q10, navrh.md 2.3, research 02 „AI asistent (streaming, tool UI)“) nemá vzniknout.** Chat s nástroji je přesně to, co vedlo k OpenClaw, IntentAgentu a 120k řádkům mrtvého kódu, a je to rozhraní, které potřebuje návod („co mu můžu říct?“). Karta pokrývá všechny použitelné případy; čtecí otázky („kolik mi dluží Novák?“) jsou karta bez akce. Doporučuji do rozhodnutí zapsat: *Remeslobot nemá chat.*

**D3. ADR 0019 vybírá zálohu podle češtiny, ne podle EU.** ElevenLabs Scribe v2 má nejlépe dokumentovanou češtinu, ale žádnou dokumentovanou EU rezidenci (jen Enterprise „custom terms“), takže jako produkční záloha pro hlas zákazníků řemeslníka nevyhovuje Q36. Deepgram má EU endpoint i češtinu. Navrhuji záložního poskytovatele změnit.

**D4. Diktát jako „adaptér nad akcemi jiných modulů“ (navrh.md 2.2) je příliš málo.** Modul `Cards` má vlastní data (karty, revize, volání, preference, příchozí zprávy), vlastní akci (`ExecuteCard`) a vlastní bezpečnostní pravidla. Je to plnohodnotný modul, ne adaptér, a měl by mít vlastní ADR (0022 „Karta jako jediný výstup AI“).

**D5. „Diktát“ jako pojem (CONTEXT.md) je úzký a zavádějící.** Fotka ani přeposlaný e-mail nejsou diktát. Pojem rozšířit, nebo nahradit „Vstup“ (Input) + „Karta“ (Card). Dávám přednost dvojici Vstup/Karta.

**D6. Onboarding v navrh.md fáze 1 (ARES, přihlášení, členství) nevede k hodnotě.** Cíl Q27 „první faktura do 5 minut“ je ve fázi 8 jen „měřený“. V mém plánu je to „hotovo, když“ fáze 3 a onboarding je rozhovor; členství a nastavení přijdou až po první faktuře.

**D7. Mírný nesouhlas s uživatelovou formulací „AI first systém“.** Není to AI first, je to *vstup first*: AI je neviditelný překladač mezi tím, co řemeslník řekne, a doménovými akcemi. Řemeslníka má „vyrazit dech“ to, že neviděl formulář, ne to, že mluví s AI. Marketing může říkat AI; produkt by měl slovo AI schovat (žádná ikona jiskřiček, žádný „asistent“ se jménem).

**D8. Research 01 řadí „hlas/AI vytváření nabídky“ mezi kandidáty diferenciace vedle veřejného profilu.** Po tomto návrhu je karta *jediná* diferenciace, která se nedá okopírovat za víkend; profil a widget konkurence dohoní. Priorita fází to odráží (profil ve fázi 6).

S ostatním souhlasím, včetně toho, že potvrzení je vždy ťuknutí člověka (ADR 0007), N1, N2, N3 (párování z formuláře), N5–N10.

---

## 11. Spike (scratch, mimo repo)

Adresář `/private/tmp/claude-501/-Users-tomaslachmann-Desktop-work-Personal-Standaweb/aee80a74-77d7-4ad7-a666-0cacb348b2a7/scratchpad/ai-a/` (soubory `spike_cost.py`, `spike_cost_output.txt`). Bez API klíče k žádnému poskytovateli, takže spike **nevolal žádný model**; ověřil jen velikosti a náklady:

1. Sestavil reprezentativní prompt karty: systémový pokyn (česky, s pravidly z 6.4), schémata 8 proposable akcí s popisy, schéma karty, kontext firmy (24 uložených položek, 20 zákazníků, 3 zakázky) a přepis 30 s řeči. Výsledek: stabilní prefix 5 244 znaků ≈ **1 872 tokenů**, kontext firmy 2 381 znaků ≈ **850 tokenů**, přepis 288 znaků ≈ 102 tokenů, výstup karty se 2 akcemi a 4 řádky 1 090 znaků ≈ 389 tokenů (odhad 2,8 znaku/token; skutečné číslo změří `count_tokens` v S3).
2. Spočítal náklady pro dva scénáře a pět LLM + čtyři STT z cen ověřených 30. 10. 2026 (tabulka 5.3). Závěr: STT je 70–90 % nákladů; LLM s cache je pod 1 Kč/firma/měsíc u Haiku 5.5 a Mistral Small 4.
3. **Neověřil:** češtinu Voxtral 3, mikrofon v iOS PWA, dostupnost Haiku 5.5 na Bedrocku ve Frankfurtu, minimální cachovatelný prefix Haiku 5.5, kvalitu extrakce. To jsou S1–S3.

### Zdroje ověřené 30. 10. 2026

- Mistral ceny a modely: https://docs.mistral.ai/inference/pricing ; jazyky STT: https://docs.mistral.ai/studio/audio/specs-and-limits/languages ; regionální inference: https://docs.mistral.ai/inference/regional-inference ; ZDR: https://docs.mistral.ai/admin/monitor-comply/zero-data-retention
- Anthropic ceny: https://platform.claude.com/docs/en/about-claude/pricing ; data residency (`inference_geo` jen `global`/`us`): https://platform.claude.com/docs/en/manage-claude/data-residency ; vision (tokeny podle rozměru): https://platform.claude.com/docs/en/build-with-claude/vision
- OpenAI ceny: https://developers.openai.com/api/docs/pricing ; data residency: https://developers.openai.com/api/docs/guides/your-data
- ElevenLabs: https://elevenlabs.io/pricing/api ; https://elevenlabs.io/docs/capabilities/speech-to-text
- Deepgram: https://deepgram.com/pricing ; https://developers.deepgram.com/docs/models-languages-overview
- Gemini ceny: https://ai.google.dev/gemini-api/docs/pricing ; Vertex lokace a `eu` multi-region: https://docs.cloud.google.com/vertex-ai/generative-ai/docs/learn/locations
- Laravel AI SDK (STT provideri, structured output, SSE): https://laravel.com/docs/13.x/ai-sdk
- Web Share Target: https://developer.mozilla.org/en-US/docs/Web/Progressive_web_apps/Manifest/Reference/share_target ; https://caniuse.com/mdn-manifests_webapp_share_target ; https://developer.chrome.com/docs/capabilities/web-apis/web-share-target
- MediaRecorder: https://caniuse.com/mediarecorder ; SpeechRecognition: https://developer.mozilla.org/en-US/docs/Web/API/SpeechRecognition ; Web Push iOS 16.4: https://webkit.org/blog/13878/web-push-for-web-apps-on-ios-and-ipados/
- Neověřeno (stránky se bez JS nenačetly nebo neexistují): ceník Amazon Bedrock pro Claude v EU regionech, ceník Vertex AI, ceník Google Speech-to-Text.
