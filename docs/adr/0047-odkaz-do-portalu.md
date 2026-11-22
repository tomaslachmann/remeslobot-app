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
- **Nabídka a „Přijímám“ (#274).** Stránka ukáže poslední odeslanou verzi každé nabídky zakázky ze snímku verze (položky, částka k úhradě s větou o dani, platnost, stav); koncept nad ní ne. Když o dani verze nejde říct pravdivou větu, neukáže žádnou částku, jen že cenu potvrdí řemeslník, a přijetí nenabídne. Krok `accept` má za předmět odeslanou verzi, kterou stránka ukázala, a volá `AcceptQuote`; novější odeslaná verze je odmítnutí s textem pro zákazníka. Před přijetím je povinný jednorázový kód (ADR 0005, `AcceptanceCode`): „Přijímám“ (krok `request_code`) pošle příjemci odkazu SMS s kódem přes port SMS jako kód pro přihlášení, nikdy do místnosti ani do události; uložený je jen otisk HMAC vázaný na odkaz, verzi nabídky a klíč formuláře přijetí. Kód má 6 číslic, platí 10 minut a nejvýš 5 pokusů, nový jde poslat po 60 sekundách, nejvýš 5 za hodinu na odkaz a 10 za 24 hodin na číslo příjemce a počítá se do globálního denního stropu SMS s kódem, který sdílí s přihlášením (#13); špatný, prošlý a vyčerpaný kód mají vlastní texty (422). Kód se spotřebuje až po provedeném přijetí, dvojí odeslání téhož formuláře přehraje výsledek. Zprávu s kódem si vyžádal zákazník sám, takže se na ni neuplatní tiché hodiny, zeď 22–06, strop zahajovaných zpráv, okno ani `contact_refused`. Příjemce bez čísla, na které jde poslat SMS, „Přijímám“ nedostane, dotaz ano (kód e-mailem přinese #244). Dokud SMS nedoručuje skutečný operátor (#17), portál „Přijímám“ mimo `local` a `testing` nenabízí (`SmsSender::delivers()`); výjimka skutečného ovladače nesmí nést text SMS, protože v něm je kód.
- **Kdo vydává a odvolává.** Obě akce mají třídy „na potvrzení, dokud řemeslník oblast nepovolí“ a „zákazník nikdy“: řemeslník a systém je provedou, parťák za uživatele bez povolení jen navrhne, zákazník přes odkaz ani parťák v rozhovoru se zákazníkem je neprovedou.
- **Únik odkazu.** Stránky portálu posílají `Referrer-Policy: no-referrer` a `Cache-Control: private, no-store`, nejsou k indexování a nenačítají nic z cizích domén. Aplikace token ani URL s ním nezapisuje do logu. Přístupový log webového serveru nesmí cestu `/p/…` zapisovat celou (nastavení serveru, #119).
- **Sloučení lidí.** Odkazy sloučeného člověka přejdou na výsledného (krok sloučení `portal_links`).

## Zvažované možnosti

- Podepsané URL Laravelu (`temporarySignedRoute`): zamítnuto, nejdou zneplatnit jednotlivě a mají pevnou expiraci.
- Odkaz na zákazníka napříč zakázkami: zamítnuto, kontaktní osoba by viděla zakázky jiných kontaktních osob.

## Zatím neřešené

- Jednorázový kód pro další citlivé akce (podpis protokolu, ADR 0005) a kód e-mailem pro příjemce bez mobilního čísla (#244).
- Událost „zákazník otevřel“: #278.
- Výměna tokenu za krátkou portálovou relaci v samostatné cookie (návrh 0021): není. Token je v cestě každého požadavku a ověřuje se pokaždé, takže odvolání platí hned.
- Vydání a odvolání odkazu z mobilu a nástrojem parťáka: akce existují, API ani nástroj zatím ne.
