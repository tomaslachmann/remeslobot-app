---
status: accepted
---

# Backend je modulární monolit v Laravelu s jedním vstupem pro zápis a vším v Postgresu

Backend je jedna Laravel aplikace (`apps/api`, ADR 0010) rozdělená na moduly v `app/Domain/<Modul>`: doménové akce, Hlídač, tah parťáka, kanály, návrhy, kalendář, doklady, šuplík, lidé. Modul smí jiný modul volat jen přes jeho rozhraní; architektonické testy to hlídají. Vedle ní běží jen Node gateway pro WebSockety a streamovaný přepis (ADR 0034). Mikroslužby ne: staví jeden člověk s agenty a hranice modulů vynucují testy, ne síť.

Každý zápis jde přes jedno rozhraní `Actions::run(Actor, Command): Result`. Akce jsou samostatné třídy (`IssueInvoice`, `ConfirmAppointment`…), ale pevné hranice, ověření podpisu zařízení u peněžních akcí, idempotence, transakce, krok do deníku a doménové události jsou jen v tomto vstupu. Nová akce, nový kanál ani nový AI nástroj je tak nemůže obejít. Zpřesňuje navržený ADR 0013.

Data, fronta úloh, transakční outbox doménových událostí a zámky jsou v PostgreSQL; Redis zatím ne. Každý řádek nese `company_id` a oddělení firem jistí kromě aplikačního filtru i row-level security (navržený ADR 0011, tímto přijatý). Výlohu a portál renderuje Laravel na serveru; živý chat výlohy jde přes Node gateway. Kontrakt mezi mobilem a API je OpenAPI generované z Laravelu a z něj TS klient v `packages/contracts`.

Upřesnění z implementace (#10):
- Zápis do firemních tabulek vynucuje databáze: RLS povolí INSERT, UPDATE a DELETE jen s transakčním příznakem `app.in_action`, který nastavuje jen `Actions::run`, a to na ID firmy aktéra. Akce za firmu A tak nezapíše do firmy B ani přepnutím kontextu; vnořená akce za jinou firmu příznak dočasně přepne. Chrání to před omylem, ne před úmyslem (příznak jde v SQL nastavit ručně), proto ho test hledá v kódu.
- Výjimka uvnitř akce vrátí celou transakci včetně záznamu příkazu; neúspěšné pokusy se zatím nezapisují (`failed` by potřeboval druhé spojení). Konflikt verze a odmítnutí se zapisují; výjimkou je odmítnutá `CreateCompany`, protože firma, ke které by záznam patřil, ještě neexistuje.
- Za kterou firmu kód pracuje, říká `CompanyContext` ve dvou úrovních. `scope()` firmu drží jen v PHP a transakci neotevírá; `run()` navíc otevře transakci a nastaví v ní `app.company_id` pro RLS a zevnitř je zároveň scope. Volání modelu v tahu parťáka běží ve scope, ne v `run()`: jinak by spojení desítky sekund viselo `idle in transaction` a akce v tahu by byly savepointy jedné dlouhé transakce. `Actions::run` dál používá `run()`.
- Výjimkou z „zápis jen přes akce“ jsou technické logy, které nejsou doménový stav: záznamy volání modelu (`model_calls`) zapisuje jediný zapisovač (`ModelCall::record`) vlastním spojením `pgsql_log` v krátké transakci mimo transakci volajícího, best-effort. Čtou se hlavním spojením v `CompanyContext::run`, kde je hlídá RLS. Tabulka proto nedostane standardní politiky ze `CompanyTable::enableRls` ani trigger proti mazání, ale `CompanyTable::enableLogRls`:
  - Firma záznamu se bere jen ze scope volajícího; zápis si kontext otevře ve své transakci na `pgsql_log`. Vstup volání (`Prompt`) firmu nenese.
  - Bez firmy smí být jen eval (`check (company_id is not null or purpose = 'eval')`); jiné volání bez firmy aplikace odmítne ještě před modelem.
  - Čtení pod RLS jen pro firmu v kontextu. Záznamy bez firmy (evaly) aplikace nevidí.
  - Zápis jen za firmu v kontextu (`company_id is not distinct from app.company_id`), bez příznaku akce. Bez kontextu jde zapsat jen záznam bez firmy.
  - Práva nastaví migrace celá, nezávisle na výchozích právech schématu: aplikační roli, roli logu i retenční roli všechno odebere, pak aplikaci dá jen SELECT, logu SELECT a INSERT a retenci SELECT a DELETE. UPDATE a DELETE aplikace nemá, takže pokus skončí chybou, ne tichou nulou. Migrace pod některou z těch rolí srozumitelně selže.
  - `company_id` je nullable kvůli evalům a cizí klíč na `companies` má `on delete cascade`: technický log zaniká s firmou, i před uplynutím retence. Referenční akce běží s právy vlastníka tabulky, takže projde i přes RLS a bez práva aplikace mazat.
  - Test politik tabulku vyjímá jménem (`Tests\Support\TechnickeLogy`) a ověřuje její vlastní tvar politik.
- Mazání po retenci (`model:prune`) běží spojením `pgsql_retention` pod rolí `remeslobot_retention`: `BYPASSRLS`, ale ne superuser ani vlastník schématu, a na `model_calls` smí jen SELECT a DELETE. Práva na tabulku jí dává migrace, výchozí práva nemá. Spojení nemá výchozí roli a bez `DB_RETENTION_USERNAME` srozumitelně selže až při použití. Retence záznamů volání je nejvýš 30 dní a vynucuje ji databáze (`retain_until > created_at` a nejvýš o 720 hodin později); záznam s delší retencí (`AI_CALLS_RETENTION_DAYS`) se nezapíše a chyba zápisu se nahlásí.
- Role a práva databáze jsou v jednom souboru `docker/postgres/roles.sql`, který používá lokální Docker, CI i eval sada.

## Considered Options

- Mikroslužby po modulech: zamítnuto, provozní režie bez užitku pro jednoho vývojáře.
- Redis pro frontu a cache: odloženo, pro pilot s desítkou firem stačí Postgres a je to o jednu infrastrukturu míň.
- Samostatná frontendová aplikace pro výlohu a portál (Next.js): zamítnuto, další nasazovaná věc; realtime už drží gateway.
- Ruční tvar odpovědí API bez kontraktu: zamítnuto, agenti by tvar hádali.

## Consequences

- Nahrazuje navržený ADR 0012 (SPA, PWA a kontrakt) v části o kontraktu; PWA padla ve vizi.
- Přechod na Redis nebo samostatnou frontu je později možný bez změny modulů, outbox zůstává.
