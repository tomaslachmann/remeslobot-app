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

## Consequences

- Nahrazuje navržené ADR 0022 (karta jako jediný zápis AI); jeho roli přebírají návrh a krok (CONTEXT.md) a odesílání podle ADR 0033.
- ADR 0014 platí s tím, že časová osa zakázky je filtr logu, ne `job_events`.
- Test izolace firem v CI pokrývá i složené cizí klíče a transakční RLS v dlouho běžícím workeru.
- Offline fronta není (ADR 0043); idempotence a verze agregátů zůstávají.

### Upřesnění: uživatelský kontext (#100)

`app.user_id` se stejně jako firma nastavuje jen v transakci; uživatel vidí vlastní členství i bez výběru firmy. K nalezení ID před přihlášením slouží pouze úzké funkce `SECURITY DEFINER` podle identifikátoru (telefon, Apple, Google), vedle obdobné funkce pro směrování zpráv na firmu. Funkce vrací pouze ID, má pevnou `search_path` a přístup jen aplikační role. Přihlášení a ověření identity poskytovatele řeší #13; funkce přijímá již ověřený identifikátor.


### Vlastnictví akce (#100, rozhodnutí zakladatele 2. 11. 2026)

Vlastníka záznamu akce určuje vlastník agregátu, nikoli aktér. `UserAction` běží přes `Actor::user` bez firmy, s `app.in_action = user:<id>` a záznamem v uživatelské tabulce `user_action_invocations`; firemní akce zůstává v `action_invocations`. Uživatel může být aktérem obou druhů. Akce různých vlastníků se nevnořují: změna, která zasáhne oba vlastníky, jsou dvě akce za sebou. Akce nad účtem a zařízeními jsou uživatelské, pozvání, přijetí a ostatní pracovní data jsou firemní. Přijmout členství smí jen pozvaný aktér ve vlastním uživatelském kontextu. Založení firmy je firemní akce s uživatelem jako aktérem; schválení s podpisem zařízení je také firemní akce, která klíč zařízení pouze čte. Firemní log nesmí obsahovat přihlašovací údaje účtu; `UserAction` nelze provést jako firemní. Uživatelské akce nezapisují do firemního logu doménových událostí; jejich stopou je `user_action_invocations`. Obecné pravidlo o doménové události pro každou změnu agregátu se zatím vztahuje na firemní agregáty.

Přihlašovací identity jsou odděleny do `user_identities` s RLS a nejsou součástí profilu viditelného kolegům. Staré kontakty migrují bez příznaku ověření a jejich existence nenahrazuje prokázání identity. Do #13 jsou zápisy identit aplikační rolí uzavřené; ověřovací tok a oprávnění k zápisu zavede až #13. Firemní přístup v middleware musí před použitím `CompanyContext` ověřit aktivní členství; vlastní čekající pozvánku smí ověřený uživatel přijmout zvláštní úzce omezenou cestou.


### Upřesnění: kalendář firmy a členů (#26, rozhodnutí zakladatele 2. 11. 2026)

Firemní pracovní doba je výchozí; člen si ji může přepsat vlastní. Firemní nastavení a přepsání jednotlivých členů jsou samostatně verzované agregáty ve firemních tabulkách. Záznamy termínů, obsazených časů a nepřítomností se vážou na konkrétního člena; vlastnictví firmou samo o sobě neurčuje, kdo smí vidět obsah soukromého kalendáře. Adaptéry musí chránit soukromí a nepředávat důvody soukromého obsazení.

Nová firma nedostává tichou pracovní dobu ani odhad délky zaměření; nastavení se zjistí při seznámení (#75) a do té doby výpočet vrací typovaný stav nenastaveného kalendáře. #26 poskytuje pouze celá volná okna. Konkrétní nabízené časy, adresy, geocoding a dojezdy řeší až #143; volné okno není rezervace.
