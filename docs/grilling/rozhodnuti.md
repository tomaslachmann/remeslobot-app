# Remeslobot relaunch — rozhodnutí z grillingu

Průběžný zápis. Vstup pro domain modeling a brief pro Fable session.
Kontext: audit https://claude.ai/artifact/8kb3VrTDvUtahgoJPk3nJp, research v `docs/research/`.

## Rozhodnuto

| # | Téma | Rozhodnutí |
|---|------|------------|
| Q1 | Rozsah | Lehký přepis (ne cleanup, ne greenfield). Cíl je „perfektní stav“: méně over-engineeringu, víc intuitivní UX. Nutný upgrade PHP kvůli php2shell (CVE-2026-109618/9). Před tím research, grilling a session s Fable. |
| Q2 | Model | Relaunch jako SaaS |
| Q3 | Repozitáře | Monorepo |
| Q4 | Tickety | GitHub Issues, milník na každou fázi |
| Q5 | Flow ticketu | AC → branch + PR → TDD tam, kde je logika → skill code-review → zelené CI → merguje uživatel |
| Q6 | Pořadí | research → grilling → domain modeling (CONTEXT.md + ADR) → Fable session → grilling Fable návrhu → GitHub Issues |
| Q7 | Persona | Řemeslník OSVČ na mobilu (mobile-first); malá firma s kancelářskou silou jako rozšíření |
| Q8 | Framework | Otevřené, rozhodne research + Fable |
| Q9 | Data | Čistá DB, bez migrace dat |
| Q10 | MVP | Zákazníci, poptávky, zakázky, nabídky, faktury (ISDOC + QR), kalendář, veřejný profil + widget, portál, auth + billing. Později: AI asistent, e-mailový agent, SupplierMarket, sklad/ceník, čas a náklady, mapa zakázek. Zahodit: AiFlow, IntentAgent |
| Q11 | Research konkurence | Hotovo: `docs/research/01-konkurence-a-ux.md` |
| Q12 | Verze PHP / SAPI | Podle Q8 |
| Q20 | Přenesená daňová povinnost (§ 92e) | Ano, v MVP |
| Q21 | Fakturace | Plnohodnotná + naše AI na správu. Vše pod jednou střechou, žádná integrace s Fakturoidem |
| Q22 | Mobil | PWA s omezeným offline režimem (dnešní zakázky; fronta poznámek, fotek a stavů); nativní aplikace až později |
| Q23 | Odlišovače | Všechny: rychlost (první faktura do 5 min), AI zadávání, veřejný profil + widget, cena (vše v jednom tarifu) |
| Q24 | AI v MVP | MVP: úzká funkce „nadiktuj/napiš → koncept nabídky/zakázky“ (člověk potvrdí). Pak plný asistent. Doména od začátku navržená tak, aby každá akce šla volat jako AI nástroj |
| Q25 | Peníze pod jednou střechou | Ve druhé vlně přijaté doklady a náklady k zakázce (zisk zakázky). Daňová evidence ani podání DPH/KH ne, stačí export pro účetní |
| Q26 | Foto + předávací protokol | Ano v MVP: fotky k zakázce; protokol s podpisem prstem → PDF |
| Q27 | Rychlost | V MVP: ARES podle IČO, notifikace „zákazník otevřel“, duplikace dokladu + nedávné položky, onboarding do 5 minut končící první fakturou |
| Q28 | Veřejný profil | Stránka `remeslobot.cz/<firma>`: obory, oblast, referenční fotky, kontakt, poptávkový formulář. Vlastní doména ani katalog řemeslníků ne |
| Q29 | Widget | Vložitelný skript/iframe i sdílitelný odkaz + QR; Turnstile; zákazník může přiložit fotky |
| Q30 | Recenze | Až ve druhé vlně (výzva po dokončení zakázky přes portál) |
| Q31 | Notifikace | E-mail + web push z PWA; SMS později jako placený kredit |
| Q32 | Kalendář | Vlastní kalendář + jednosměrný iCal export |
| Q33 | Přihlášení | Google, Apple, e-mail (heslo nebo magic link) |
| Q13 | Centrum aplikace | Zakázka jako „složka“; poptávka je její první stav (poptávka → nabídnuto → domluveno → probíhá → dokončeno → vyfakturováno → zaplaceno). Nabídky, faktury, fotky, poznámky, termíny patří pod ni. Rychlá faktura bez zakázky jde vystavit taky |
| Q14 | Firma a uživatelé | Uživatel v jedné firmě, role vlastník / člen (člen: přidělené zakázky, fotky, poznámky, čas; ne finance ani nastavení). Vztah uživatel–firma v modelu M:N kvůli budoucnosti |
| Q15 | Položky | Volné řádky + uložené položky (našeptávání, auto z častých řádků); ceník/sklad později |
| Q16 | Fakturace MVP | Plátce i neplátce, § 92e, atomické číselné řady, faktura + zálohová s vyúčtováním + dobropis, auto daňový doklad k přijaté záloze, PDF/ISDOC/QR, ruční „zaplaceno“ + upomínka. Platba jako samostatná entita se zdrojem (ručně / banka), aby šla později doplnit integrace s bankou. Cizí měna později |
| Q17 | Portál | Magic link bez registrace: nabídka (schválit/odmítnout s komentářem), faktury, QR platba, podpis protokolu, fotky/zprávy; citlivé akce ověřené kódem |
| Q18 | Billing | Jeden tarif s cenou za firmu (~299 Kč/měs., doladit), 14denní trial bez karty, Stripe Billing, roční platba se 2 měsíci zdarma; model připravený na cenu za uživatele |
| Q19 | Trh a jazyk | Jen ČR (CZK, CZ DPH, ARES), i18n od začátku se zdrojem cs |
| Q34 | Značka | Ponechat Remeslobot; v kódu neutrální interní název |
| Q35 | Online platba zákazníkem | Druhá vlna, v MVP QR. Návrh (Stripe Connect/GoPay, poplatky, KYC, párování) ale zdokumentovat už teď jako ADR |
| Q36 | Hosting | EU region; poskytovatele navrhne Fable. AI zpracovatelé s DPA, EU nebo SCC |
| Q37 | Marketingový web | Přesunout do monorepa, přepsat po MVP |
| Q38 | Poptávka z profilu/widgetu | Rovnou zakázka ve stavu „poptávka“ + zákazník (párování podle e-mailu/telefonu); push; přijmout / odmítnout s důvodem. Zákazník jen s odmítnutou poptávkou se v seznamu nezobrazuje |
| Q39 | Stavy zakázky | Automaticky podle událostí, ruční změna vždy možná, stavy lze přeskočit; koncový stav zrušeno/ztraceno s důvodem |
| Q40 | Tým | Zakázka má 0..n přiřazených členů, termín má pracovníka; člen vidí jen své zakázky; pro OSVČ neviditelné |
| Q41 | Konec trialu | Jen pro čtení (data i export dostupné), profil/widget dál sbírá poptávky viditelné po zaplacení; smazání na žádost nebo po 12 měsících nečinnosti s upozorněním |
| Q42 | Revize/varianty nabídek | Revize v MVP (verze s historií, zákazník vidí aktuální, schválení se váže na konkrétní verzi); varianty ve druhé vlně |

## Scénáře z domain modelingu

| # | Scénář | Rozhodnutí |
|---|--------|------------|
| S1 | Ztraceno vs zrušeno | Dva koncové stavy, oba se strukturovaným důvodem (statistiky, asistent) |
| S2 | Vícepráce | Další nabídka ke stejné zakázce |
| S3 | Kdy je zakázka zaplacená | Když jsou všechny vystavené doklady plně uhrazené |
| S4 | Rychlá faktura dodatečně k zakázce | Ano, přiřazení není obsah dokladu |
| S5 | SVJ jako zákazník | Zákazník = SVJ s fakturačními údaji; místo realizace i volitelná kontaktní osoba jsou na zakázce; odkaz do portálu jde kontaktní osobě |
| S6 | Formulář v režimu jen pro čtení | Po 7 dnech bez předplatného se formulář na profilu skryje (zůstane kontakt); řemeslník dostane e-mail „máte X nových poptávek“ |

## Výchozí předpoklady (platí, pokud je uživatel nezamítne)

- E-maily zákazníkům odchází jako „<Firma> přes Remeslobot“ s reply-to na řemeslníka; vlastní odesílací doména později.
- PDF dokladů: jedna šablona s logem a barvou firmy.
- AI diktování: čeština, přepis hlasu na serveru, poskytovatele vybere Fable; koncept vždy potvrzuje člověk; AI akce se logují.
- GDPR: řemeslník je správce dat svých zákazníků, Remeslobot zpracovatel (zpracovatelská smlouva v obchodních podmínkách); export a smazání dat firmy.
- Vystavené doklady se nemažou ani nepřepisují (oprava = dobropis); uchování 10 let.
- Audit log změn u zakázek a dokladů.
