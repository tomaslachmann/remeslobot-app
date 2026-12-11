---
status: accepted
---

# Odkaz do portálu je náhodný token vázaný na zakázku a příjemce

Realizace ADR 0005 pro #34 v modulu `App\Domain\CustomerPortal` (CONTEXT: Portál). Vychází z návrhu `docs/fable/adr-navrhy/0021-odkaz-do-portalu.md`; jako technický návrh realizace ho přijal orchestrátor 22. 11. 2026. Části návrhu, které #34 neřeší, jsou níž jako zatím neřešené, ne jako přijaté.

Odchylky od návrhu 0021 přijal zakladatel 22. 11. 2026 (komentář v #34): token se nevyměňuje za relaci v cookie a ověřuje se při každém požadavku; portál jedná jako `Actor::customerLink` se stropem na zákazníka a zakázku drží stránky portálu; hlídání zakázky v jádru akcí doplní #35. Třídy rizika `IssuePortalLink` a `RevokePortalLink` schválil zakladatel týž den.

## Rozhodnutí

- **Token.** Odkaz je `/p/<token>`, token je 32 bajtů z CSPRNG v base64url (`RandomToken`). Server drží jen jeho SHA-256 (`portal_links.token_hash`, unikát napříč firmami). Token není v databázi, v záznamu příkazu ani v logu událostí, takže vydaný odkaz nejde ukázat znovu: vydá se nový a starší platí dál.
- **Rozsah.** Odkaz patří jedné zakázce a jednomu příjemci, zákazníkovi zakázky nebo její kontaktní osobě. Jinému člověku ho akce nevydá.
- **Platnost.** Odkaz platí, dokud ho nikdo neodvolal (`RevokePortalLink`, nejde vrátit), dokud je příjemce zákazníkem nebo kontaktní osobou zakázky a dokud zakázka neskončila před víc než 90 dny. Zakázka čas konce nemá; bere se čas její poslední změny v koncovém stavu, takže lhůta může být jen delší. Platnost se ověřuje při každém požadavku, žádná relace ji nepřežije.
- **Neplatný odkaz.** Neznámý, odvolaný i prošlý token dají stejnou stránku s výzvou napsat řemeslníkovi. Stránka neříká, proč odkaz neplatí, ani jestli kdy existoval.
- **Hledání.** Firmu k tokenu najde jen úzká funkce `find_company_id_by_portal_token` (`SECURITY DEFINER`, vrací jen ID firmy, spustit ji smí jen aplikace). Odkaz, zakázka a všechno další se čte pod RLS této firmy.
- **Aktér.** Portál jedná jako `Actor::customerLink` (příjemce odkazu) pod stropem verdiktu s rozsahem zákazníka a zakázky odkazu (`PortalLinks::actor`, `VerdictCeiling::onJob`, #35). `Actions::run` tak odmítne akci, která se týká jiného zákazníka nebo jiné zakázky, i téhož zákazníka, a akci, která zakázku nedeklaruje (`ConcernsJob`, fail-closed); všechno vrací `outside_ceiling_scope`. Dohody, ceník a data lidí odmítá třída rizika (`forbidden_for_customer`). Stránky portálu berou zakázku z odkazu, nikdy ze vstupu.
- **Kontaktní osoba a termíny.** Kontaktní osoba zakázky s odkazem smí s termínem totéž co zákazník (zakladatel 22. 11. 2026 v #35: „Totéž co zákazník“): potvrdit, navrhnout jiný čas, zrušit a po uvolnění vybrat nový čas. Modul strany termínů (`CustomerLinkParty`) pouští zákazníka i kontaktní osobu zakázky (`Job::involves`).
- **Kroky s termínem (#35).** Potvrzení, přesun, zrušení nebo stažení žádosti a výběr času po uvolnění posílá stránka jako POST bez CSRF tokenu. Portál nemá relaci ani cookie, takže oprávnění je jen token v cestě a ověřuje se při každém požadavku. Dvojí odeslání chytí klíč idempotence ze skrytého pole formuláře (každý formulář má vlastní), souběžnou změnu chytí verze termínu z vykreslené stránky (409). Token je jen v adrese stránky: formuláře se posílají bez `action` na tutéž adresu `/p/{token}` a krok, jeho předmět (`subject`, u kroků termínu termín), klíč i verzi nesou ve skrytých polích. Kroky jsou moduly v registru (`PortalSteps`), jádro portálu se podle kroku nevětví. Neprovedený krok zákazník vidí jen jako text podle kódu odmítnutí (`lang/cs/portal.php`), nikdy jako důvod akce psaný pro parťáka nebo řemeslníka.
- **Dotaz z portálu (#274).** „Mám dotaz“ u odeslané nabídky je příchozí zpráva kanálu `portal` jedinou cestou příjmu (`Inbox::receive`, karanténa, tah zákazníka). Vkládá ji systém firmy, odesílatel je jen z odkazu a zpráva jde do jeho vlastní místnosti jako jeho SMS, takže kontaktní osoba nedostane tah v rozsahu celého zákazníka. Do portálu se neodpovídá (`RoomReplyChannel`): odpověď jde kanálem poslední příchozí zprávy téhož autora z jiného kanálu, jinak SMS. Odeslání kroku má limit na odkaz a hodinový na adresu jako zpráva z výlohy.
- **Nabídka a „Přijímám“ (#274).** Stránka ukáže poslední odeslanou verzi každé nabídky zakázky ze snímku verze (položky, částka k úhradě s větou o dani, platnost, stav); koncept nad ní ne. Když o dani verze nejde říct pravdivou větu, neukáže žádnou částku, jen že cenu potvrdí řemeslník, a přijetí nenabídne. Krok `accept` má za předmět odeslanou verzi, kterou stránka ukázala, a volá `AcceptQuote`; novější odeslaná verze je odmítnutí s textem pro zákazníka. Přijetí je jeden krok bez jednorázového kódu: stačí osobní odkaz (dodatek ADR 0005, rozhodnutí zakladatele 4. 12. 2026). Dvojí odeslání téhož formuláře přehraje výsledek přes klíč idempotence formuláře jako u ostatních kroků. Přijetí se nabídne každému příjemci odkazu, i bez mobilního čísla a bez doručující SMS. Verzi bez pravdivé věty o dani krok nepřijme ani z ručně poslaného formuláře.
  - *Původně (#274 část E, 23. 11. 2026, zrušeno 4. 12. 2026):* před přijetím byl povinný jednorázový kód z SMS (`AcceptanceCode`, krok `request_code`) vázaný na odkaz, verzi a klíč formuláře, 6 číslic, 10 minut, 5 pokusů, se stropy na odkaz, číslo příjemce a globálním denním stropem SMS s kódem; příjemce bez čísla, na které jde poslat SMS, a portál bez doručující SMS „Přijímám“ nedostali.
- **Kdo vydává a odvolává.** Obě akce mají třídy „na potvrzení, dokud řemeslník oblast nepovolí“ a „zákazník nikdy“: řemeslník a systém je provedou, parťák za uživatele bez povolení jen navrhne, zákazník přes odkaz ani parťák v rozhovoru se zákazníkem je neprovedou.
- **Únik odkazu.** Stránky portálu posílají `Referrer-Policy: no-referrer` a `Cache-Control: private, no-store`, nejsou k indexování a nenačítají nic z cizích domén. Aplikace token ani URL s ním nezapisuje do logu. Přístupový log webového serveru nesmí cestu `/p/…` zapisovat celou (nastavení serveru, #119).
- **Sloučení lidí.** Odkazy sloučeného člověka přejdou na výsledného (krok sloučení `portal_links`).

## Dodatek: odkaz ve zprávě zákazníkovi (#277, #1530; čeká na schválení zakladatele)

Zpráva zákazníkovi s odkazem (vystavená faktura #277, nabídka #1530) by s náhodným tokenem nesla celou adresu v textu, a ten se ukládá a čte všude: `room_messages.body`, vstup `QueueMessage` v záznamu příkazu, kontext modelu a `model_calls`, API mobilu. Proto má odkaz ve zprávě odvozený token a uložený text ho nenese.

- **Zpráva nese odkaz, ne adresu.** Šablona s odkazem (`MessageTemplate::link()`) píše do textu jen zástupné místo „[odkaz do portálu]“. Zpráva nese druh a záznam odkazu (`room_messages.link_kind`, `link_ref` = ID v `portal_links`). Řemeslník, model, deník, záznam příkazu, události i mobil vidí jen zástupné místo.
- **Adresu složí jen odeslání.** Registr `MessageLinks` nahradí zástupné místo adresou na dvou místech: pro kanál (`Addressee`, SMS a e-mail) a pro výlohu zákazníka relace (`StorefrontReplies`). Rozvinutý text se nikam neukládá. Rozvíjí se jen podle odkazu v řádku zprávy, nikdy hledáním v textu, takže zástupné místo, které napíše model nebo zákazník, se nerozvine. Odkaz nese jen šablona z kódu (`MessageTemplates::renderLinked()`).
- **Token** = HMAC-SHA256 ID odkazu (`remeslobot:portal-link:v1:<id>`) klíčem odkazů, base64url, 32 bajtů (`DerivedLinkTokens`). Klíč je `PORTAL_LINK_KEY`. Ve výrobě je povinný a aplikace bez něj nenastartuje. Při vývoji se bez něj odvodí z `APP_KEY` (a jeho předchozích klíčů) přes HKDF s pevným kontextem (`remeslobot:portal-link-key:v1`), takže jiné použití `APP_KEY` token nesloží; to je jen záložní cesta pro vývoj. Server dál drží jen SHA-256 tokenu a ověřuje podle něj (`find_company_id_by_portal_token`, porovnání otisku v konstantním čase), takže odvolání a platnost jednotlivého odkazu platí beze změny. ID odkazu je z firmy a klíče idempotence (UUID v5), takže opakování i souběh vydání vrátí týž odkaz, i po odmítnutí (`PortalLinks::issueLinked()`).
- **Složení adresy ověří odkaz.** Modul odkazu (`PortalLinks::messageUrl()`) zkusí token aktuálním klíčem a pak předchozími (`PORTAL_LINK_PREVIOUS_KEYS`) a vezme jen ten, jehož otisk server drží. Odkaz musí platit (neodvolaný, neprošlý, příjemce patří k zakázce), patřit firmě zprávy a jeho příjemce musí být zákazník místnosti zprávy. Když to nevyjde, zákazník mrtvý ani cizí odkaz nedostane: odeslání skončí `failed` s důvodem `link_unavailable` (ne `unknown`, takže ani „Poslat znovu?“), výloha tu jednu zprávu vynechá a obojí se nahlásí do logu chyb.
- **Opakované odeslání a stav `unknown`.** Nový pokus (`ResendMessage`) složí adresu znovu z téhož odkazu, se stejnou kontrolou. Dohledání stavu u poskytovatele nic nevydává.
- **Výměna klíče.** Doručené odkazy platí dál: zákazník má adresu a server ověřuje uložený otisk. Adresu ale skládá i odeslání zprávy zařazené před výměnou (čeká na okno, „Ráno v …“, „Poslat i tak“), znovu odeslaná zpráva a výloha při každém čtení. Ty ji složí, jen dokud je starý klíč v `PORTAL_LINK_PREVIOUS_KEYS`. Bez něj takové zprávy neodejdou (`link_unavailable`) a výloha je vynechá. Při vývoji bez vlastního klíče totéž udělá rotace `APP_KEY` bez `APP_PREVIOUS_KEYS`.
- **Kde adresa dál je.** Mimo naše uložená data adresa s tokenem je, a tam ji tento dodatek nechrání:
  - text SMS u poskytovatele a jeho retence; e-mail u poskytovatele a v poště zákazníka;
  - prohlížeč zákazníka (historie, záložky);
  - odpověď zákazníka, která odkaz ocituje nebo přepošle: ta se uloží do `room_messages.body` jako každá příchozí zpráva a dostane se do kontextu modelu;
  - přístupový log webového serveru (cesta `/p/…`, viz výše, #119);
  - při vývoji `FakeSmsSender`, který text SMS zapisuje do lokálního logu.
- **Únik klíče.** Kdo má klíč odkazů a ID odkazu, složí jeho token. ID odkazu není tajné: je v událostech, záznamu příkazu a ve zprávě. Únik databáze spolu s klíčem (nebo s `APP_KEY` bez vlastního `PORTAL_LINK_KEY`) tedy prozradí všechny odkazy vydané pro zprávy. U náhodných odkazů z `PortalLinks::issue()` stačil k ničemu otisk a únik databáze nic neprozradil; to platí pro ně dál.
- **Hromadné zneplatnění.** Výměna klíče odkazy nezneplatní (viz Výměna klíče). Při úniku je potřeba všechny takové odkazy odvolat (`RevokePortalLink`, `portal_links.revoked_at`) a klíč vyměnit bez převzetí starého do předchozích. Nástroj na hromadné odvolání zatím není: patří k provozu serveru (`TODO(#119)`).
- **Existující náhodné odkazy** (`PortalLinks::issue()`) platí dál beze změny.

## Dodatek: odkaz na člověka bez zakázky (#1881)

Faktura smí být na člověka bez zakázky (ADR 0002). Zakladatel 9. 12. 2026 zvolil „Odkaz na člověka (Doporučeno)“: zákazník dostane stejnou SMS s odkazem a QR jako u zakázky a stránka ukáže jeho faktury bez zakázky.

- **Komu odkaz patří.** Odkaz smí patřit člověku bez zakázky (`portal_links.job_id` je `null`, příjemce v `person_id`). Komu odkaz patří, rozhoduje jen `PortalLink`.
- **Co stránka ukáže.** Jen vystavené doklady bez zakázky toho člověka (faktury i dobropisy), bez řádku zakázky, termínů a nabídek. Doklady jeho zakázek neukáže, odkaz zakázky zase neukáže jeho doklady bez zakázky. PDF jen k dokladu, který stránka ukazuje.
- **Kroky zakázky nejdou.** Termín ani nabídka přes odkaz na člověka nejdou, ani u zakázky téhož zákazníka. Strop aktéra je bez zakázky fail-closed (`VerdictCeiling::withoutJob()`): akci, která deklaruje zakázku (`ConcernsJob`), odmítne `outside_ceiling_scope`.
- **„Otevřel“.** Zákazník, který otevře odkaz na člověka, dostane u dokladů na stránce „otevřel“ stejně jako u odkazu zakázky (#1915). Akce zápisu bere odkaz: zakázku deklaruje z odkazu, u odkazu na člověka žádnou (`ConcernsJob::jobId()` je `null`). Strop bez zakázky propustí jen akci, která zakázku nedeklaruje; strop zakázky akci bez zakázky dál odmítne.
- **Platnost.** Odkaz na člověka platí, dokud ho nikdo neodvolá. Lhůta 90 dní po konci platí jen pro odkaz zakázky; odkaz na člověka žádnou zakázku, od jejíhož konce by běžela, nemá.
- **Faktura přiřazená k zakázce (#1918).** Zakladatel 11. 12. 2026: „Odkaz ji ukazuje dál (Doporučeno)“. Když řemeslník doklad bez zakázky přiřadí k zakázce (`AssignDocumentToJob`), každý neodvolaný odkaz na téhož člověka si jeho vystavené doklady zapamatuje (tabulka `portal_link_documents`, zapisuje ji jen `PortalLink::keepAssigned()`) a ukazuje je dál i s PDF, QR a „otevřel“. Jiné doklady té zakázky odkaz na člověka neukáže, kroky zakázky přes něj dál nejdou a strop zůstává bez zakázky. Odkaz vydaný až po přiřazení ho neukáže, stejně jako odkaz po změně zákazníka zakázky (fail-closed). Vazba je na odkaz, takže při sloučení lidí jde s ním.
- **Sloučení lidí.** Odkaz přejde na výsledného člověka a s ním i jeho doklady bez zakázky (#1882).
- **Vydání a odeslání.** Zprávu s odkazem posílá vlastník dokladu: u faktury bez zakázky dostane zákazník po souhlasu na kartě odkaz na sebe stejnou SMS jako u zakázky (#1907). „Nepište mi“ i chybějící kontakt platí stejně. Odkaz na člověka je na firmu jeden: další zpráva použije jeho platný neodvolaný odkaz a nový vznikne, až když žádný platný není (po odvolání; rozhodnutí orchestrátora 11. 12. 2026).

## Zvažované možnosti

- Podepsané URL Laravelu (`temporarySignedRoute`): zamítnuto, nejdou zneplatnit jednotlivě a mají pevnou expiraci.
- Odkaz na zákazníka napříč zakázkami: zamítnuto, kontaktní osoba by viděla zakázky jiných kontaktních osob.

## Zatím neřešené

- Jednorázový kód pro podpis protokolu (ADR 0005): rozhodne se, až se podpis bude stavět.
- Událost „zákazník otevřel“: #278.
- Výměna tokenu za krátkou portálovou relaci v samostatné cookie (návrh 0021): není. Token je v cestě každého požadavku a ověřuje se pokaždé, takže odvolání platí hned.
- Vydání a odvolání odkazu z mobilu a nástrojem parťáka: akce existují, API ani nástroj zatím ne.
