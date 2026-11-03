---
status: accepted, upřesněno ADR 0041 a 0043
---

# Aktuální stav v tabulkách, jeden neměnný log událostí, malé agregáty a explicitní souběh

Aktuální stav žije v běžných tabulkách. Vedle nich je **jeden append-only log doménových událostí** celé firmy (`domain_events`), který je zároveň transakčním outboxem (ADR 0035): událost vzniká ve stejné transakci jako změna stavu a konzumenti (Hlídač, push, projekce) čtou s vlastním kurzorem. Příběh dokladu, časová osa zakázky, detail dne i stopa v rozhovoru jsou dotazy nad tímto logem. Samostatné tabulky historie (`job_events` z ADR 0014) nevznikají. Plný event sourcing ne: ověření reality v Hlídači potřebuje dotazy nad aktuálním stavem a GDPR výmaz by v něm byl drahý (ADR 0040).

**Návrh** a **krok** nejsou pohledy nad logem, ale vlastní agregáty s životním cyklem (čeká, rozhodnuto, vráceno). Vedle nich `action_invocations` zaznamená každý příkaz poslaný do `Actions::run`, i odmítnutý pevnou hranicí; právě to je „zahodil“ v deníku.

Pravidla pro data:
- **Agregát = jedna transakce.** Zakázka; nabídka s verzemi; doklad s položkami; platba s alokacemi; člověk; termín; zpráva v místnosti; pravidlo s verzemi; návrh; krok. Jedna transakce mění jeden agregát a zapíše událost. Jediná povolená výjimka: přepočet stavu zakázky (ADR 0014) je synchronní projektor v téže transakci.
- **Souběh:** agregáty nesou `version` a příkaz nese očekávanou verzi. Rozhodnutí o návrhu je `UPDATE … WHERE status = 'pending'`: první vyhrává, druhý dostane „už vyřízeno“. Schválení je vázané na hash obsahu návrhu, který podepisuje i biometrický klíč zařízení. Konflikt verze (typicky dvě zařízení) dostane „zastaralé“, nikdy „poslední vyhrává“.
- **Idempotence:** každý pokus o příkaz je vlastní řádek; klíč je unikátní ve firmě jen pro rozpracovaný nebo konečný výsledek (`pending`, `ok`, `conflict`, částečný index), takže odmítnutí pevnou hranicí nebo podpisem zůstane v historii a stejný příkaz jde po nápravě poslat se stejným klíčem znovu; klíč nejde použít pro jiný příkaz; příchozí zprávy UNIQUE `(provider, provider_message_id)`; odchozí zprávy mají stavy `queued → dispatching → sent` s dohledáním u poskytovatele, SMS se nikdy neposílá znovu naslepo; Hlídač UNIQUE `(rule_version_id, trigger_key)`.
- **Vrácení** odchozí zprávy je zpožděné odeslání (`dispatch_after`, stav `queued`). Po odeslání už jen kompenzační příkaz, nikdy mazání. Okno na vrácení mají jen mail a SMS; výloha a hovor ho nemají (upřesněno ADR 0041).
- **Žádný obecný soft delete.** Explicitní stavy (zrušeno, ukončeno, nahrazeno); skutečně se maže jen koncept a výmaz osobních údajů.
- **Identity** jsou UUIDv7 a může je vygenerovat i telefon (idempotence požadavku, ADR 0043). Sloučení dvou lidí nechá přesměrování starého ID na nové.
- **Čas:** `timestamptz` a IANA časové pásmo firmy; „den“ (`local_date`) se ukládá explicitně při zápisu, protože `AT TIME ZONE` nejde do generovaného sloupce. Data plnění a splatnosti jsou `date`. České svátky jsou data. Termíny jsou `tstzrange` s `EXCLUDE` proti překryvu u jednoho pracovníka.
- **Oddělení firem (upřesňuje ADR 0011):** RLS kontext se nastavuje `set_config('app.company_id', …, true)`, tedy jen pro transakci, ne pro spojení. Politiky mají i `WITH CHECK`. Cizí klíče v rámci firmy jsou složené `(company_id, id)`, takže odkaz na záznam jiné firmy databáze odmítne. Úzké funkce `SECURITY DEFINER` slouží k nalezení ID podle identifikátoru (směrování zprávy či přihlášení uživatele) a ke čtení míst nových událostí workerem (upřesnění níž).

Log událostí má pevné pořadí čtení: `bigserial` se commituje mimo pořadí, proto konzumenti čtou jen události pod hranicí nejstarší rozpracované transakce (`pg_snapshot_xmin`), aby žádnou nepřeskočili. Aplikační role nemá na `domain_events` UPDATE ani DELETE.

Upřesnění z implementace (#11):
- **Pořadí čtení je (transakce zápisu, `seq`), ne samotné `seq`.** Každá událost nese `tx_id xid8` (transakci, která ji zapsala) a konzument čte jen události s `tx_id < pg_snapshot_xmin(pg_current_snapshot())` v pořadí `(tx_id, seq)`. Transakce pod hranicí jsou všechny dokončené a nová s menším `tx_id` už nevznikne, takže se nic nepřeskočí, i když starší transakce zapíše vyšší `seq` a commitne dřív než mladší s nižším (filtr podle hranice s kurzorem jen podle `seq` by tu mladší přeskočil). Kurzor v `event_consumers` je proto dvojice `(last_tx_id, last_seq)`. Hranici drží každá otevřená transakce s přiděleným ID v celém clusteru: dlouhá transakce konzumenty zdrží, nic neztratí. Pořadí platí uvnitř transakce; mezi transakcemi nemusí odpovídat příčině (událost pozdější transakce může přijít dřív), proto konzument čte stav z tabulek a záznam, na který událost odkazuje, si ověří. Jestli konzument potřebuje snímek REPEATABLE READ, zůstává otevřené.
- `tx_id`, `occurred_at` (čas databáze) a `local_date` (den v časovém pásmu firmy) doplní trigger, hodnoty z aplikace se přepíšou; `seq` je `generated always as identity`.
- Událost zapisuje jen `ActionContext::record()` uvnitř `Actions::run` a odkazuje na svůj příkaz složeným cizím klíčem `causation_id → action_invocations`. Tabulku chrání `CompanyTable::appendOnly` místo `enableRls`: čtení podle firmy, zápis jen v akci, aplikační role nemá UPDATE, DELETE ani TRUNCATE (chyba, ne tichá nula), trigger proti mazání proto nemá.
- **Typ události je modul za rozhraním `EventType`** v podsložce `Events` modulu, kterému patří, registrovaný tagem `EventsServiceProvider::TYPES`. Registr (`EventTypes`) odmítne dvě stejná jména, schéma s polem ze seznamu zakázaných (`ForbiddenFields`, ADR 0040) a payload, který přesně neodpovídá schématu. Schéma zná jen ID (UUID), číslo, ano/ne a hodnotu z pevného výčtu, volný text vyjádřit nejde.
- **Konzument je modul za rozhraním `Consumer`** registrovaný tagem `EventsServiceProvider::CONSUMERS`; pouští je worker `php artisan events:work`. Každá událost je jedna transakce v `CompanyContext::run` firmy události: na začátku `pg_try_advisory_xact_lock` konzumenta a kontrola kurzoru (zámek nepřidělí ID transakce, takže čtení ostatních nezdrží), pak zpracování a na konci posun kurzoru porovnáním se starou hodnotou. Zpracování a posun se commitnou spolu, nebo spolu zmizí. `handle` dělá jen krátkou práci v databázi (transakce, která zapisuje, drží hranici čtení všem konzumentům); účinky mimo databázi (push, model) jdou přes job po commitu klíčovaný ID události.
- Když konzument selže, kurzor zůstane před událostí a další pokus se odloží exponenciálně (1 s, 2 s… nejvýš 15 min, `event_consumers.failures`, `retry_at`); nahlásí se jen první selhání na dané události. Konzument na vadné události stojí pro všechny firmy: dead-letter nebo odstavení po firmách je otevřené a řeší se před #39.
- Nový konzument začíná podle `Consumer::startsAt()`: `StartFrom::Beginning` od začátku logu, `StartFrom::Now` od hranice nejstarší rozpracované transakce (co je commitnuté, přeskočí).
- Worker čte místa nových událostí napříč firmami úzkou funkcí `SECURITY DEFINER` `domain_event_positions` (`search_path = pg_catalog, pg_temp`), která vrací jen `(tx_id, seq, company_id)` a smí ji spustit jen aplikace; obsah události čte až v kontextu její firmy pod RLS. Vedle ní existují úzké funkce pro směrování příchozí zprávy a přihlášení.
- **`tx_id` platí jen v clusteru, kde vznikl.** Logická obnova (`pg_dump`/`pg_restore`) do nového clusteru začne čítač transakcí znovu, takže kurzor by stál za všemi novými událostmi a tiše by je přeskočil. Funkce proto kurzor s transakcí za `pg_snapshot_xmax` odmítne chybou („cursor from another cluster“). Po logické obnově vlastník schématu nastaví starým událostem `tx_id = '0'` a každému kurzoru `(last_tx_id, last_seq) = ('0', poslední zpracované seq)` (postup v README). Fyzická obnova (zálohy WAL, replika) čítač zachová.
- Zatím bez `correlation_id` a typovaných vazeb `job_id`, `person_id`, `document_id` z datového modelu: přidají je tickety, které zavedou korelaci tahů a tabulky zakázek, lidí a dokladů (se složeným cizím klíčem a indexem `(company_id, x_id, seq)`).

Upřesnění z implementace (#21):
- **Odmítnutí akcí je samostatný výsledek, ne konflikt verze.** Konflikt znamená „načti znovu a pošli s aktuální verzí“. Když akce příkaz odmítne podle stavu nebo vstupu (neplatný identifikátor, identifikátor jiného člověka), vyhodí `Rejection` a `Actions::run` vrátí výsledek `rejected` se strojově čitelným kódem v datech (`invalid_identifier`, `identifier_taken` s `owner_person_id`, na které jde navázat sloučením lidí) a textem v `reason`. Stav se nezmění, záznam příkazu zůstane. Jako odmítnutí pevnou hranicí není konečné: stejný příkaz se stejným klíčem se provede znovu, nepřehraje se.
- **Přidání role nebo identifikátoru člověku nenese očekávanou verzi**: přidání je množinové, souběh nic nepřepíše a „zastaralé“ by jen obtěžovalo. Verzi agregátu přesto posune. Co člověk už má, se nepřidá znovu.
- **Zámky v jednom pořadí**: nejdřív zámky identifikátorů (seřazené, `TransactionLock` do konce transakce), pak řádek agregátu `FOR UPDATE` (`LockedAggregate`, ID, které není UUID nebo patří jiné firmě, je 404). Párování odesílatele drží jen zámek identifikátoru, takže souběžné zprávy z neznámého čísla založí jednoho člověka.
- **Příjem zprávy a párování odesílatele jsou dvě akce za sebou**, ne vnořené: nejdřív `ResolveSender` (agregát člověk), pak příjem zprávy s `person_id` (agregát zpráva).

Upřesnění z implementace (#22):
- **Unikát příchozí zprávy platí v rámci firmy**: `(company_id, provider, provider_message_id)`. Globální unikát by pod RLS prozradil existenci zprávy jiné firmy a cizí ID zprávy (výloha) by mohlo zablokovat zprávu jiné firmy. Opakované doručení je táž zpráva jen se stejným kanálem, autorem, místností a obsahem; jinak je to kolize ID a příjem ji odmítne (`provider_message_conflict`), stejně jako `InvocationLog` odmítne klíč jiného příkazu. Duplicitu pozná `Inbox` čtením dřív, než cokoli zapíše; souběh řadí `TransactionLock` (rozsah `inbound_message`).
- **Zpráva ze skrytého nebo neplatného čísla se neztratí**: nikdo se nezaloží a zpráva jde do místnosti bez člověka (`rooms.person_id NULL`), jedné na rozhovor u poskytovatele (`conversation_key`), jinak vlastní, aby se zprávy různých neznámých lidí nemíchaly.
- **Příjem zprávy běží mimo vnější transakci** (`OutsideTransaction`): jeho příkazy musí být samostatné transakce.

Upřesnění z implementace (#31):
- **Rozhodnutí o návrhu je podmíněný zápis** `UPDATE … WHERE status IN ('pending', 'cancel_offered')` bez předchozího zámku řádku: souběžné odpovědi čekají na zámek řádku, první zapíše, druhá po přehodnocení podmínky nezmění nic a dostane odmítnutí `already_decided` („Už vyřízeno.“). Je to `Rejection`, ne konflikt verze: poslat odpověď znovu s aktuální verzí nedává smysl. Opakovaný požadavek téhož telefonu se stejným klíčem vrátí uložený výsledek.
- **Podpis se váže na otisk obsahu**: odpověď s podpisem je akce `AnswerSignedProposal` (`RequiresSignature`) a nese otisk, který řemeslník viděl; jiný otisk než `payload_hash` návrhu je odmítnutí `payload_changed`. Bez podpisu projde jen nezávazná odpověď (zamítnutí); souhlas s návrhem, který podpis vyžaduje, je `signature_required`. Podepisují se bajty kanonického JSON (RFC 8785) `{company_id, proposal_id, payload_hash, answer}` (`ProposalSignature::message`, `RequiresSignature::signedMessage`), takže podpis nejde přenést na jinou firmu, návrh ani odpověď. Odložený příkaz, který podpis vyžaduje, běží za řemeslníka, který souhlasil, a jeho vnitřní akce ověří tutéž zprávu s uloženým podpisem (exekutor to hlídá). Ověření klíčem zařízení zavede #50, do té doby žádný podpis neprojde.
- **Rozhodnutý návrh vyřídí konzument logu** (`ProposalExecutor`), ne volající: odložený příkaz, krok deníku a vyřízení návrhu jsou tři příkazy různých agregátů za sebou, každý s klíčem odvozeným z ID návrhu, v transakci zpracování události (jako každý zápis konzumenta). Po pádu se zpracování zopakuje a klíče zajistí, že se nic neprovede dvakrát. Aktéra odloženého příkazu volí modul příkazu, a tím i vlastníka dat: příkaz nad daty uživatele je uživatelská akce (`Actor::user`) za firemními akcemi exekutoru, ne vnořená do nich.
- **Navazující krok bez odpovědi** (připomenutí otázky, nabídka zrušení schválení) najde plánovač napříč firmami úzkou funkcí `SECURITY DEFINER` `proposal_follow_ups_due` (vrací jen ID firmy a návrhu) a provede ho akcí firmy pod RLS, stejně jako worker logu čte místa událostí.

## Consequences

- Nahrazuje navržené ADR 0022 (karta jako jediný zápis AI); jeho roli přebírají návrh a krok (CONTEXT.md) a odesílání podle ADR 0033.
- ADR 0014 platí s tím, že časová osa zakázky je filtr logu, ne `job_events`.
- Test izolace firem v CI pokrývá i složené cizí klíče a transakční RLS v dlouho běžícím workeru.
- Offline fronta není (ADR 0043); idempotence a verze agregátů zůstávají.

### Upřesnění: uživatelský kontext (#100)

`app.user_id` se stejně jako firma nastavuje jen v transakci; uživatel vidí vlastní členství i bez výběru firmy. K nalezení ID před přihlášením slouží pouze úzké funkce `SECURITY DEFINER` podle identifikátoru (telefon, Apple, Google), vedle obdobné funkce pro směrování zpráv na firmu. Funkce vrací pouze ID, má pevnou `search_path` a přístup jen aplikační role. Přihlášení a ověření identity poskytovatele řeší #13; funkce přijímá již ověřený identifikátor.


### Upřesnění: přihlášení a zařízení (#13)

- Uživatele před přihlášením najde jen úzká funkce podle ověřeného identifikátoru: `find_user_id_by_{způsob}` (telefon, Apple, Google) a nově `find_user_id_by_access_token` podle SHA-256 přístupového tokenu (vrací jen ID, jen nezneplatněný token na nezneplatněném zařízení). Všechny zakládá `UserTable::lookupFunction` se stejnými pojistkami.
- Middleware `user` po ověření tokenu pustí celý požadavek v `UserContext::run`; middleware `company` otevře `CompanyContext::run` jen po ověření aktivního členství přes politiku vlastního členství (cizí firma i čekající pozvánka = 404).
- `devices`, `access_tokens` a `user_consents` jsou uživatelské tabulky (`UserTable::enableRls`), zapisuje je `Actor::user`. Firmu, členství a roli při registraci zapisují firemní akce za nového vlastníka.
- Kód z SMS je v technické tabulce `sign_in_codes` bez RLS (sdílená výjimka v testu izolace): drží jen HMAC otisky čísla a kódu, počet špatných pokusů a zámek. Řádek se zamyká `FOR UPDATE`, takže souběžné pokusy se počítají všechny a správný kód projde jen jednou.
- Aplikace smí do `user_identities` jen vkládat, a to jen identitu, kterou v téže transakci ověřil způsob přihlášení: restriktivní politika `user_identity_verified` porovná řádek s transakčním příznakem `app.verified_identity`, který nastavuje jen `SignIn` (arch test). Měnit ani mazat identitu aplikace nesmí.
- Apple a Google ověřují jednorázový nonce od serveru (`sign_in_nonces`), takže tentýž ID token podruhé neprojde.
- Odmítnutá akce, která zakládá vlastníka (`CreatesOwner`: založení firmy, registrace), se nezapisuje: rozpracovaný záznam se smaže a volající dostane odmítnutí (dřív výjimka).

### Vlastnictví akce (#100, rozhodnutí zakladatele 2. 11. 2026)

Vlastníka záznamu akce určuje vlastník agregátu, nikoli aktér. `UserAction` běží přes `Actor::user` bez firmy, s `app.in_action = user:<id>` a záznamem v uživatelské tabulce `user_action_invocations`; firemní akce zůstává v `action_invocations`. Uživatel může být aktérem obou druhů. Akce různých vlastníků se nevnořují: změna, která zasáhne oba vlastníky, jsou dvě akce za sebou. Akce nad účtem a zařízeními jsou uživatelské, pozvání, přijetí a ostatní pracovní data jsou firemní. Přijmout členství smí jen pozvaný aktér ve vlastním uživatelském kontextu. Založení firmy je firemní akce s uživatelem jako aktérem; schválení s podpisem zařízení je také firemní akce, která klíč zařízení pouze čte. Firemní log nesmí obsahovat přihlašovací údaje účtu; `UserAction` nelze provést jako firemní. Uživatelské akce nezapisují do firemního logu doménových událostí; jejich stopou je `user_action_invocations`. Obecné pravidlo o doménové události pro každou změnu agregátu se zatím vztahuje na firemní agregáty.

Výslovná výjimka (#31): uživatelský odložený příkaz návrhu (`DeferredCommand::actor` = `Actor::user`) běží v transakci konzumenta logu, ve které je nastavené `app.company_id` firmy návrhu. Nevnořuje se do firemní akce (běží mezi akcemi exekutoru) a zápis do firemních tabulek mu RLS nepustí, protože uživatelská akce nemá firemní `app.in_action`. Vzor platí jen pro exekutor návrhů a do HTTP se nepřenáší: požadavek otevírá vždy jen kontext jednoho vlastníka.

Přihlašovací identity jsou odděleny do `user_identities` s RLS a nejsou součástí profilu viditelného kolegům. Staré kontakty migrují bez příznaku ověření a jejich existence nenahrazuje prokázání identity. Do #13 byly zápisy identit aplikační rolí uzavřené; od #13 smí aplikace identitu jen vložit po ověření (viz výš). Firemní přístup v middleware musí před použitím `CompanyContext` ověřit aktivní členství; vlastní čekající pozvánku smí ověřený uživatel přijmout zvláštní úzce omezenou cestou.


### Upřesnění: kalendář firmy a členů (#26, rozhodnutí zakladatele 2. 11. 2026)

Firemní pracovní doba je výchozí; člen si ji může přepsat vlastní. Firemní nastavení a přepsání jednotlivých členů jsou samostatně verzované agregáty ve firemních tabulkách. Záznamy termínů, obsazených časů a nepřítomností se vážou na konkrétního člena; vlastnictví firmou samo o sobě neurčuje, kdo smí vidět obsah soukromého kalendáře. Adaptéry musí chránit soukromí a nepředávat důvody soukromého obsazení.

Nová firma nedostává tichou pracovní dobu ani odhad délky zaměření; nastavení se zjistí při seznámení (#75) a do té doby výpočet vrací typovaný stav nenastaveného kalendáře. #26 poskytuje pouze celá volná okna. Konkrétní nabízené časy, adresy, geocoding a dojezdy řeší až #143; volné okno není rezervace.


### Upřesnění: typované vazby události (#145)

Typovanou vazbu (`domain_events.job_id`, později `person_id`, `document_id`) deklaruje typ události přes rozhraní `LinksAggregates` (sloupec => ID), `EventLog` ji jen zapíše. Jádro logu jména agregátů nezná a podle druhu události se nevětví (architektonický test). Vazbu nese každá událost, která k zakázce patří, i když je agregátem něco jiného (nabídka, termín): její typ vrátí `job_id` z payloadu. Vazba nesmí přepsat vlastní sloupec logu.
