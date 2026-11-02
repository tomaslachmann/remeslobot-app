---
status: accepted, upřesněno ADR 0041
---

# Backend je modulární monolit v Laravelu s jedním vstupem pro zápis a vším v Postgresu

Backend je jedna Laravel aplikace (`apps/api`, ADR 0010) rozdělená na moduly v `app/Domain/<Modul>`: doménové akce, Hlídač, tah parťáka, kanály, návrhy, kalendář, doklady, šuplík, lidé. Modul smí jiný modul volat jen přes jeho rozhraní; architektonické testy to hlídají. Vedle ní běží jen Node gateway pro WebSockety a streamovaný přepis (ADR 0034). Mikroslužby ne: staví jeden člověk s agenty a hranice modulů vynucují testy, ne síť.

Každý zápis jde přes jedno rozhraní `Actions::run(Actor, Command): Result`. Akce jsou samostatné třídy (`IssueInvoice`, `ConfirmAppointment`…), ale pevné hranice, ověření podpisu zařízení u peněžních akcí, idempotence, transakce, krok do deníku a doménové události jsou jen v tomto vstupu. Nová akce, nový kanál ani nový AI nástroj je tak nemůže obejít. Zpřesňuje navržený ADR 0013.

Data, fronta úloh, transakční outbox doménových událostí a zámky jsou v PostgreSQL; Redis zatím ne. Každý řádek nese `company_id` a oddělení firem jistí kromě aplikačního filtru i row-level security (navržený ADR 0011, tímto přijatý). Výlohu a portál renderuje Laravel na serveru; živý chat výlohy jde přes Node gateway. Kontrakt mezi mobilem a API je OpenAPI generované z Laravelu a z něj TS klient v `packages/contracts`.

Upřesnění z implementace (#10):
- Zápis do firemních tabulek vynucuje databáze: RLS povolí INSERT, UPDATE a DELETE jen s transakčním příznakem `app.in_action`, který nastavuje jen `Actions::run`, a to na ID firmy aktéra. Akce za firmu A tak nezapíše do firmy B ani přepnutím `app.company_id` v SQL. Přepnout firmu v kontextu jiné firmy nejde vůbec (ani vnořenou akcí za jinou firmu), vnořit akci téže firmy jde. Chrání to před omylem, ne před úmyslem (příznak jde v SQL nastavit ručně), proto ho test hledá v kódu.
- Výjimka uvnitř akce vrátí celou transakci včetně záznamu příkazu; neúspěšné pokusy se zatím nezapisují (`failed` by potřeboval druhé spojení). Konflikt verze a odmítnutí se zapisují; výjimkou je odmítnutá `CreateCompany`, protože firma, ke které by záznam patřil, ještě neexistuje.
- Za kterou firmu kód pracuje, říká `CompanyContext` ve dvou úrovních. `actingFor()` říká „za koho pracuju“: firmu drží jen v PHP a transakci neotevírá. (Jméno není `scope`, aby se nepletlo s doménovým Rozsahem z `CONTEXT.md`.) `run()` navíc říká „pracuju s daty firmy“: otevře transakci, nastaví v ní `app.company_id` pro RLS a zevnitř je zároveň `actingFor()`. Čtení modelů s `BelongsToCompany` i `Company` (`CompanyScope`) i stráže zápisu (`BelongsToCompany`, `Company`) chtějí aktivní `run()` téže firmy na spojení modelu (`CompanyContext::active()`); pod samotným `actingFor()` selžou, protože RLS by bez `app.company_id` čtení tiše vrátila prázdné a UPDATE a DELETE provedla na 0 řádcích. Bez kontextu vrátí čtení nic jako dřív. V kontextu firmy nejde přepnout na jinou (`actingFor()` ani `run()` jiné firmy, na žádném spojení, v žádném směru), aby se kontext v PHP a `app.company_id` nerozešly. Volání modelu v tahu parťáka běží v `actingFor()`, ne v `run()`: jinak by spojení desítky sekund viselo `idle in transaction` a akce v tahu by byly savepointy jedné dlouhé transakce. `Actions::run` dál používá `run()`.
- Výjimkou z „zápis jen přes akce“ jsou technické logy, které nejsou doménový stav: záznamy volání modelu (`model_calls`) zapisuje jediný zapisovač (`ModelCall::record`) vlastním spojením `pgsql_log` v krátké transakci mimo transakci volajícího, best-effort. `pgsql_log` se přihlašuje stejnou aplikační rolí, druhou login roli pro log nezavádíme: spojení je tu jen kvůli samostatné transakci, kterou rollback volajícího nesmaže. Čtou se hlavním spojením v `CompanyContext::run`, kde je hlídá RLS. Tabulka proto nedostane standardní politiky ze `CompanyTable::enableRls` ani trigger proti mazání, ale `CompanyTable::enableLogRls`:
  - Firma záznamu se bere jen z `actingFor()` volajícího; zápis si kontext otevře ve své transakci na `pgsql_log`. Vstup volání (`Prompt`) firmu nenese.
  - Samostatná transakce nevidí nic necommitnutého a čeká na zámky volajícího: cizí klíč na `companies` potřebuje sdílený zámek řádku firmy. Model se proto nevolá se zamčenou firmou (`FOR UPDATE`): `pgsql_log` má `lock_timeout` 5 s, takže zápis po něm selže, nahlásí se (`report`) a odpověď modelu se vrátí, místo aby proces čekal sám na sebe. Ani v transakci, která firmu zakládá: tam zápis nečeká, firmu ještě nevidí a hned selže na cizím klíči (23503), nahlásí se a odpověď se vrátí.
  - Bez firmy smí být jen eval (`check (company_id is not null or purpose = 'eval')`); jiné volání bez firmy aplikace odmítne ještě před modelem.
  - Čtení pod RLS jen pro firmu v kontextu. Záznamy bez firmy (evaly) aplikace nevidí.
  - Zápis jen za firmu v kontextu (`company_id is not distinct from app.company_id`), bez příznaku akce. Bez kontextu jde zapsat jen záznam bez firmy.
  - Práva nastaví migrace celá, nezávisle na výchozích právech schématu: aplikační i retenční roli (`App\Support\Tenancy\Roles`) všechno odebere, pak aplikaci dá SELECT a INSERT a retenci SELECT a DELETE. UPDATE a DELETE aplikace nemá, takže pokus skončí chybou, ne tichou nulou. Migrace srozumitelně selže, když některá z rolí v `pg_roles` chybí nebo když běží pod některou z nich; přihlašovací údaje retence nepotřebuje.
  - `company_id` je nullable kvůli evalům a cizí klíč na `companies` má `on delete cascade`: technický log zaniká s firmou, i před uplynutím retence. Referenční akce běží s právy vlastníka tabulky, takže projde i přes RLS a bez práva aplikace mazat.
  - Test politik tabulku vyjímá jménem (`Tests\Support\TechnickeLogy`) a ověřuje její vlastní tvar politik.
- Mazání po retenci (`model:prune`) běží spojením `pgsql_retention` pod rolí `remeslobot_retention`: `BYPASSRLS`, ale ne superuser ani vlastník schématu, a na `model_calls` smí jen SELECT a DELETE. Práva na tabulku jí dává migrace, výchozí práva nemá. Spojení nemá výchozí roli a bez `DB_RETENTION_USERNAME` srozumitelně selže až při použití. Retence záznamů volání je nejvýš 30 dní a vynucuje ji databáze, `model:prune` běží každou hodinu (záznam zmizí nejvýš 30 dní + 1 h po vzniku): `created_at` i `retain_until` doplní trigger z času databáze a z `retention_days` (1 až 30, den po 24 hodinách nezávisle na letním čase), čas z aplikace se ignoruje a `model:prune` porovnává s `now()` databáze. Záznam s delší retencí (`AI_CALLS_RETENTION_DAYS`) se nezapíše a chyba zápisu se nahlásí. Všechna spojení mají sezení v UTC.
- Role a práva databáze jsou v jednom souboru `docker/postgres/roles.sql`, který používá lokální Docker, CI, eval sada i produkce. Hesla a jméno vlastníka dostává z proměnných psql a u existujících rolí vynutí atributy (aplikace `NOBYPASSRLS`, retence `BYPASSRLS`). Pouští ho superuser, nebo na spravovaném Postgresu role s `CREATEROLE`, `CREATEDB` a `BYPASSRLS`: `SUPERUSER` a `REPLICATION` smí měnit jen superuser, proto je skript odebere jen pod superuserem a jinak je ověří v `pg_roles` a skončí chybou dřív, než cokoli změní. Migrace, které rolím nastavují práva, ověří i to, že se spojení v konfiguraci přihlašují právě k těmto rolím.

Upřesnění bezpečnosti akcí a údržby (#96):
- Běžná firemní či uživatelská akce před provedením ověří existenci svého vlastníka a podrží `FOR KEY SHARE` proti jeho smazání do konce transakce. Založení firmy a uživatele má výslovný kontrakt `CreatesOwner` a existenci ověří při dokončení; budoucí registrace v #13 implementuje také `UserAction`. Agregáty se zamykají `FOR NO KEY UPDATE`, který řadí souběžné změny a nekoliduje s tímto zámkem ani s cizími klíči. Přímý `FOR UPDATE` na vlastníkovi uvnitř akce může způsobit deadlock při souběhu; totéž platí pro změnu klíčových sloupců, která zámek povýší.
- Vnořená akce nesmí mít vlastní idempotenční klíč; křížené zámky klíčů při vnoření tak nevzniknou. Vnoření bez klíče a samostatné akce s klíčem v jedné vnější transakci zůstávají možné. Transakce s více klíči musí používat klíče odvozené z jednoho agregátu nebo události a získávat je vždy ve stejném pořadí; transakční zámky zůstávají až do vnějšího commitu, jinak i sourozenecké akce mohou uváznout v deadlocku.
- `InvocationLog` vrátí výsledek až po dokončení existujícího rozpracovaného záznamu; chybějící, cizí nebo již dokončený záznam je chyba a transakce se vrátí.
- Mazací trigger běžné role nadále vyžaduje příznak akce; role s `BYPASSRLS` nebo superuser smí mazat bez něj jen v mezích svých výslovných databázových práv. Stejná výjimka platí pro firemní i uživatelská data a slouží řízené retenci a výmazu, nikoli aplikačnímu zápisu.

Upřesnění ze systému nad agentem (ADR 0041, 0042):
- Tah parťáka je modul `Assistant` (tah, brána nástrojů, katalog nástrojů), krystalizace modul `Crystallization` (schémata bloků, stabilizátor slotů).
- `assistant_turns`, `assistant_turn_steps`, `dictations` a `company_spend_days` jsou technické logy jako `model_calls`: nejsou doménový stav, zapisují se mimo `Actions::run` a mají vlastní RLS politiku podle jeho vzoru. Jejich retenci určuje ADR 0040.
- Pro tah parťáka zápis záznamu volání modelu není best-effort: když selže, selže volání a tah se opakuje. Útrata do `company_spend_days` se zapisuje v téže transakci jako záznam volání; když transakce selže, zapíše se samostatně s opakováním z fronty a alarmem. Pro ostatní účely zůstává zápis záznamu best-effort.
- S navrženou změnou ADR 0034 běží z image gateway dvě služby: gateway (WebSockety aplikace, výlohy a diktátu) a `voice` (telefon).

## Considered Options

- Mikroslužby po modulech: zamítnuto, provozní režie bez užitku pro jednoho vývojáře.
- Redis pro frontu a cache: odloženo, pro pilot s desítkou firem stačí Postgres a je to o jednu infrastrukturu míň.
- Samostatná frontendová aplikace pro výlohu a portál (Next.js): zamítnuto, další nasazovaná věc; realtime už drží gateway.
- Ruční tvar odpovědí API bez kontraktu: zamítnuto, agenti by tvar hádali.

## Consequences

- Nahrazuje navržený ADR 0012 (SPA, PWA a kontrakt) v části o kontraktu; PWA padla ve vizi.
- Přechod na Redis nebo samostatnou frontu je později možný bez změny modulů, outbox zůstává.
