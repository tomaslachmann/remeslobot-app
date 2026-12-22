# Datový model Remeslobotu

Nový model pro relaunch (čistá databáze, ADR 0001). Pojmy jsou z `CONTEXT.md`; v tabulkách se používá kódový název. Rozhodnutí, ze kterých model vychází: ADR 0003, 0004, 0006, 0007, 0014, 0032–0044.

Dokument popisuje **tvar dat a invarianty**, ne migrace. Sloupce jsou uvedené tam, kde nesou rozhodnutí; běžné (`created_at`, `updated_at`) se nevypisují.

---

## 1. Společná pravidla pro všechny tabulky

| Pravidlo | Proč | ADR |
|---|---|---|
| Primární klíč `id uuid` (UUIDv7), smí ho vygenerovat telefon | řazení podle času, idempotence požadavku | 0038, 0043 |
| Každá firemní tabulka má `company_id NOT NULL` a RLS politiku s `USING` i `WITH CHECK` | oddělení firem, fail-closed | 0011, 0038 |
| Uživatelská tabulka má `user_id` a RLS podle `app.user_id`; zapisuje se jen v akci za uživatele | osobní data a záznamy příkazů nejsou firemní | 0038, 0040 |
| Cizí klíče v rámci firmy jsou složené `(company_id, x_id) → (company_id, id)` | databáze odmítne odkaz na záznam jiné firmy | 0038 |
| Agregáty nesou `version int` | optimistické zamykání, konflikt dvou zařízení = „zastaralé“ | 0038 |
| Žádný obecný soft delete; místo něj stavové sloupce | unikáty a GDPR | 0038 |
| Částky `bigint` v haléřích + `currency char(3)`; množství `numeric(12,3)` | žádné skryté zaokrouhlení | 0039 |
| Čas `timestamptz`; den `local_date date` uložený při zápisu podle časového pásma firmy | „den“ se nesmí posunout se změnou času | 0038 |
| Osobní údaje nikdy v `domain_events.payload` | GDPR výmaz | 0040 |
| Retence: `retain_until` tam, kde se liší od výchozí třídy | retenční třídy jako data | 0040 |

Zkratka **[A]** u tabulky znamená kořen agregátu: jedna transakce mění právě jeden agregát a zapíše událost.

---

### Uživatelské tabulky (#100)

`users` zpřístupňuje jen ID a jméno, kolegům výhradně přes aktivní členství. `user_identities` je přístupná jen vlastníkovi; aplikace do ní smí jen vkládat identitu, kterou v téže transakci ověřil způsob přihlášení (politika `user_identity_verified` a příznak `app.verified_identity`, #13), měnit ani mazat ne. `user_emails` drží neověřený e-mail z registrace, také jen pro vlastníka: kolegové ho nevidí a přihlásit se jím nejde (#210). `UserAction` vlastní uživatel, jeho záznam je v `user_action_invocations`. `memberships` zůstává firemní tabulkou; pozvaný vidí vlastní členství a jen on je smí přijmout. Middleware #13 musí před nastavením firemního kontextu ověřit aktivní členství; výjimkou je úzce vymezené přijetí vlastní čekající pozvánky po ověření uživatele.

## 2. Firma a přístupy

```mermaid
erDiagram
  companies ||--o{ memberships : ""
  users ||--o{ memberships : ""
  users ||--o{ devices : ""
  users ||--o{ user_identities : ""
  users ||--o| user_emails : ""
  users ||--o{ user_action_invocations : ""
  companies ||--|| subscriptions : ""
  companies ||--o{ access_grants : ""
  companies ||--o{ company_exports : ""
  companies ||--o{ number_series : ""
```

| Tabulka | Klíčové sloupce | Invarianty |
|---|---|---|
| `companies` [A] | `slug` (výloha), `ico`, `vat_payer`, `price_basis` (`net`, `gross`; jeden na firmu, výchozí `net`, #526), `timezone` (IANA), `trade` (obor), `region` (kde firma pracuje, #571; není to telefonní region), `assistant_name`, `assistant_voice`, `mode` (`trial`, `active`, `reduced`) | `slug` unikátní globálně |
| `users` | `name` | ostatním členům viditelné jen ID a jméno |
| `user_identities` | `user_id`, `kind`, `identifier`, `verified_at` | jen vlastník; ověřený identifikátor je unikátní pro druh; neověřený nelze použít k přihlášení |
| `user_emails` | `user_id`, `email` | jen vlastník; nejvýš jeden na uživatele, malými písmeny, neověřený a neunikátní; povinný u registrace telefonem, účet z Apple a Google ho mít nemusí (#210) |
| `user_action_invocations` | `user_id`, `actor_kind`, `actor_id`, `command_type`, `input`, `idempotency_key`, `outcome`, `result` | uživatelský záznam, RLS podle vlastníka; idempotence v rámci uživatele |
| `company_bank_accounts` | `prefix`, `number`, `bank_code` (české číslo bez nul zleva), `iban` (dopočtený), `is_default`, `removed_at` (odebraný účet, #82) | IBAN patří k číslu (CHECK včetně modulo 97); nejvýš jeden výchozí na firmu (částečný unikát); IBAN unikátní ve firmě jen mezi neodebranými, takže odebraný účet jde přidat znovu; odebraný nesmí být výchozí (CHECK) a nikde se nenabízí; mění ho jen vlastník s podpisem zařízení a chrání ho verze firmy; vystavené doklady nesou vlastní snímek účtu (`supplier_snapshot.bank_account`), odebrání je nemění (#271, #82) |
| `memberships` | `user_id`, `role` (`owner`, `member`), `state` (`pending`, `active`) | přijetí jen pozvaným; pilot: jeden owner na firmu |
| `devices` | `user_id`, `platform`, `push_token`, `live_activity_token`, `live_activity_start_token`, `live_activity_started_at`, `live_activity_closed_at`, `next_stop_sent`, `signing_public_key`, `key_created_at` | ID generuje telefon; zařízení jiného uživatele si nikdo nepřivlastní; odhlášení zařízení smaže i s push tokenem (rozhodnutí zakladatele v #13); klíč pro podpis peněžních akcí vzniká v Secure Enclave / Keystore, server drží jen veřejný (#13 zavádí `platform`, `push_token`, #495 další zastávku na zamčené obrazovce, zbytek #275) |
| `access_tokens` | `user_id`, `device_id`, `token_hash`, `last_used_at` | jen SHA-256 tokenu; token patří zařízení téhož uživatele (složený cizí klíč); vyprší po 90 dnech nečinnosti a použití ho prodlouží (rozhodnutí zakladatele v #13, `sign_in.token`); nové přihlášení na zařízení jeho dřívější tokeny smaže |
| `user_consents` | `user_id`, `kind`, `version`, `given_at` | povinné souhlasy z registru při registraci, s verzí textu |
| `user_document_views` | `user_id`, `kind`, `version`, `content_hash`, `language`, `offered_at`, `opened_at` | zobrazení dokumentu k přečtení (informace o zpracování údajů) při registraci: znění nabídnuté odkazem a zvlášť otevřené, aspoň jeden čas; jedno znění na řádek (unikát s jazykem); ne souhlas, nic neblokuje; jen vydané znění, i starší verze (#178); po registraci zapíše přihlášený uživatel otevření (`POST /me/document-views`), opakované otevření téhož znění jen posune `opened_at` (#342) |
| `sign_in_codes` | `address_hash` (telefon nebo e-mail podle kanálu, #210), `code_hash`, `expires_at`, `sent_at`, `sent_count`, `sent_window_start` | technická tabulka bez RLS; jen HMAC otisky; denní strop kódů na adresu; retence `sign-in:prune` |
| `sign_in_locks` | `key_hash`, `failed_attempts`, `window_start`, `locked_until` | technická tabulka bez RLS; zámky špatných kódů podle otisku klíče: 5 pokusů zamkne číslo pro adresu (IPv6 /64) a pro zařízení, 20 za hodinu ze všech adres ho zamkne pro všechny, vždy na 15 min (rozhodnutí zakladatele v #13) |
| `sign_in_nonces` | `nonce_hash`, `expires_at` | technická tabulka bez RLS; jednorázový nonce pro Apple a Google (jen otisk); retence `sign-in:prune` |
| `subscriptions` [A] | `plan` (modul tarifu), `price_point` (měsíční cena pilotu v haléřích bez DPH, NULL u bezplatného pilotu a nových předplatných po pilotu), `currency`, `billing_period` (modul období: `month`, `year`), `minutes_included` (za měsíc minut), `minutes_used_month`, `overage_cap` (měsíční strop doplatku, haléře), `minutes_month_start` (začátek aktuálního měsíce minut), `trial_ends_at` (NULL v pilotu) | právě jedno na firmu (UNIQUE `company_id`, vzniká s firmou při registraci, #317); minuty a strop doplatku jsou měsíční a měsíc minut je nezávislý na období platby (i při roční platbě se minuty nulují každý měsíc); minuty se počítají z hovorů, ne ručně; cenový bod dává jen v placeném pilotu vyvážený los (nejméně obsazený bod tarifu, shoda losem; počty přes firmy jen úzkou funkcí `subscription_price_point_counts`); stav firmy je `companies.mode`; firmám založeným před migrací se předplatné nedoplňuje, protože existují jen vývojová data (rozhodnutí v #317) |
| `access_grants` [A] | `kind` (modul druhu: v pilotu `notifications`, `calendar`, `contacts`, `call_forwarding`; `mailbox`, `bank`, `location`, `gallery` až se svou funkcí), `user_id` (komu patří; prázdné = firmě), `state` (`offered`, `granted`, `declined`, `revoked`), `snoozed_until` | jeden záznam na `(company, kind, user_id)` (unikát `nulls not distinct`); komu přístup patří, určí modul druhu: přístup telefonu členovi, který ho dal, přesměrování hovorů a banka firmě (#77); „Teď ne“ = `declined` + `snoozed_until` za 14 dní, odebrání = `revoked` se stejným klidem (CHECK: odložení jen u `declined` a `revoked`); udělí jen uživatel sám, parťák jen nabídne; odebrání smaže data druhu (kontakty: hashe) |
| `company_exports` | `requested_by`, `state` (`preparing`, `ready`, `failed`), `missing` (kolik věcí se do archivu nedostalo), `ready_at`, `expires_at` | export dat firmy (#71); nejvýš jeden připravovaný na firmu (částečný unikát); `ready_at` a `expires_at` má právě hotový (CHECK); zapisuje se jen akcemi `StartExport` a `FinishExport`; archiv je dočasný soubor na soukromém disku (`files.root/exports`) a po 24 hodinách ho smaže `exports:clean`, řádek zůstává; cizí klíče na `companies` a `memberships` jsou `restrict` |

---

## 3. Lidé a paměť

```mermaid
erDiagram
  persons ||--o{ person_roles : ""
  persons ||--o{ person_identifiers : ""
  persons ||--o| rooms : "jedna místnost na zákazníka"
  persons ||--o{ memories : ""
  persons ||--o{ person_merges : "přesměrování"
```

| Tabulka | Klíčové sloupce | Invarianty |
|---|---|---|
| `persons` [A] | `kind` (`individual`, `organization`), `display_name`, `ico`, `dic`, `billing_address`, `tykani`, `assistant_mode` (`normal`, `silent` = „mluvím jen já“), `erased_at` | po výmazu jen anonymní kostra |
| `person_roles` | `role` (`customer`, `shop`, `colleague`, `accountant`, `helper`) | unikát `(person_id, role)` |
| `person_identifiers` | `type` (`phone`, `email`), `value_normalized` (E.164 / malá písmena), `verified` | **UNIQUE `(company_id, type, value_normalized)`**: párování jen přesnou shodou |
| `contact_syncs` [A] | `user_id`, `access` (`all`, `limited`, `none`), `version`, `synced_at` | UNIQUE `(company_id, user_id)`, složený FK na `memberships`; firemní i uživatelská RLS; stav bez synchronizace je `none`, verze 0 |
| `contact_hashes` | `user_id`, `hmac`, `synced_at` | UNIQUE `(company_id, user_id, hmac)`, složený FK na synchronizaci; firemní i uživatelská RLS; kontakty samy neznamenají soukromé |
| `person_merges` | `from_person_id`, `into_person_id`, `merged_by` (řemeslník, bez cizího klíče na `users`) | sloučení jen potvrzením řemeslníka; staré ID se přesměruje; člověk se sloučí nejvýš jednou (unikát `(company_id, from_person_id)`), se sebou nikdy (CHECK) |
| `memories` [A] | `subject_type` (`person`, `job`, `tradesman`, `none`) se sloupci `person_id`, `job_id`, `user_id` (složené cizí klíče ve firmě; `tradesman` je konkrétní člen firmy, `none` je paměť společná firmě), `kind` (`fact`, `preference`, `vocabulary`), `text`, `text_tsv` (generovaný z `text`), `origin` (`said`, `observed`, `onboarding`, `from_customer`), `origin_ref`, `valid_until`, `supersedes_id`, `forgotten_at`, `invocation_id` (záznam příkazu zápisu) | parťák zapisuje sám jen v rozhovoru s řemeslníkem, ze zákazníka jen po „Zapamatovat“ (`from_customer`); oprava je nový řádek se `supersedes_id` a stará dostane `forgotten_at` (text jí zůstane); „tohle zapomeň“ = `forgotten_at`, `text` i `text_tsv` se vyprázdní, a to i u starších znění, která paměť opravila, a vyprázdní se vstup příkazu zápisu (#284) |

Skupiny (stálý a nový zákazník) nejsou tabulka, ale pohled `person_groups_v` počítaný z zakázek a dokladů.

Upřesnění z implementace (#21):
- Role a identifikátory patří do agregátu člověka a mění se jen akcemi modulu `People` (`CreatePerson`, `AddPersonRole`, `AddPersonIdentifier`, `ResolveSender`). Přidání role nebo identifikátoru posune `version`, ale příkaz očekávanou verzi nenese: přidání nic nepřepíše. Roli nebo identifikátor, který člověk už má, akce nepřidá znovu.
- Druh identifikátoru je modul za rozhraním `IdentifierType` v registru `IdentifierTypes` (telefon, e-mail); CHECK `person_identifiers_type_check` drží stejné hodnoty. Telefon smí obsahovat jen `tel:`, `+`, číslice, mezery a oddělovače `().-/`; bez předvolby se bere jako český a číslo, které podle plánu číslování neexistuje, se odmítne (`invalid_identifier`).
- Párování odesílatele (`ResolveSender`) běží pod zámkem identifikátoru do konce transakce, takže souběžné zprávy z téhož neznámého čísla založí jednoho člověka. Známé číslo vrátí jeho člověka v jakékoli roli.
- Identifikátor, který má jiný člověk, nejde přidat: akce příkaz odmítne s kódem `identifier_taken` a `owner_person_id` (ADR 0038, upřesnění #21); lidé se slučují jen potvrzením (`person_merges`, #1110).
- `persons` má zatím jen `kind`, `display_name`, `short_name`, `initial`, `name_forms` (#458: krátké jméno, iniciála a pády od modelu, přijdou vždy spolu) a `version`; ostatní sloupce přidají tickety, které je potřebují. Stejné číslo ve dvou firmách jsou dva lidé.

Upřesnění z implementace (#1110, sloučení lidí):
- Slučuje akce `MergePersons` (vždy na potvrzení, zákazník nikdy, provede ji jen řemeslník, `tradesman_only`). Zámky: sdílený zámek nastavení odchozích zpráv, pak oba lidé v pořadí podle ID (stejné pořadí jako přiřazení místnosti, #477). Po zámcích akce odmítne člověka, který už je sloučený, i sloučení do něj (`person_already_merged`), a sloučení se sebou (`same_person`).
- Co na člověka odkazuje, převádějí kroky sloučení: rozhraní `MergeStep` v registru `MergeSteps`, každá doména svůj modul registrovaný pod `PeopleServiceProvider::MERGE_STEPS`; jádro se podle domény nevětví. Odmítnutí kroku vrátí celé sloučení. Krok domény lidí přepíše člověka identifikátorů, převede role bez duplicit (sloučenému žádná nezůstane), jméno s tvary podle pravidla v `CONTEXT.md` (převzaté jméno zapíše `person.named`), neověřené kontakty, `reply_mode` a `contact_refused`.
- Starý záznam zůstane, posune se mu verze a čtení přes jeho ID vede na výsledný záznam i přes víc sloučení za sebou (`PersonMerge::currentId`); výpis lidí v Šuplíku sloučené vynechá. Událost `person.merged` na výsledném člověku nese jen `from_person_id`.
- Zápis přes ID sloučeného člověka se odmítne kódem `person_merged` (data nesou výsledného člověka) a nepřesměruje se (#1113). Stráž `UnmergedPerson` zamkne člověka: úpravu jeho záznamu `FOR NO KEY UPDATE`, odkaz z jiné domény `FOR SHARE`. Oba zámky kolidují se zámkem sloučení, takže souběžný zápis počká a sloučení po zámku uvidí. Zákazník akce (`PersonCustomer`) je u sloučeného výsledný člověk: strop s rozsahem výsledného akci pustí ke stráži (`person_merged`), rozsah stropu uloženého pro sloučeného vede na výsledného stejně (`RiskPolicy::ceilingRefusal`), takže akci se starým ID odmítne až stráž. Stráž platí i pro místnosti (přiřazení člověku, vrácení místnosti sloučeného, ukázková místnost), dohody s rozsahem člověka a kartu přiřazení. Zámek člověka je první zámek akce, vždy před místností, stejně jako u sloučení; odchozí zpráva zamkne zákazníka místnosti před místností a sloučeného přesměruje na výsledného, neodmítne (`UnmergedPerson::shareCurrent`); místnost bez člověka, kterou mezitím přiřadili, zprávu odmítne (`room_assigned_meanwhile`), protože člověka nezamkla. Vrácení místnosti sloučeného odmítne sloučeného bez zámku člověka (`UnmergedPerson::find`): přesměrování místnosti člověka zapisuje jen sloučení pod zámkem téže místnosti. Příjem zprávy se neodmítá nikdy: autor i člověk místnosti ze vstupu (i relace výlohy) vedou pod zámkem `FOR SHARE` na výsledného; zamykají se výslední lidé v pořadí podle ID, už sloučená ID ne (`UnmergedPerson::shareCurrentMany`), takže zpráva zákazníka skončí v jeho místnosti. Odpovědi relace výlohy sloučeného čte výloha z místnosti výsledného. Převzetí odchozí zprávy po každém zámku znovu načte místnost zprávy. Výsledek sloučení nese `unanswered_ids` sloučeného (kroky se shrnutím, `SummarizesMerge`), jako přiřazení místnosti. Otázku člena u soukromého kontaktu (`contact_questions`) převede krok kontaktů na výsledného; když ji člen má u obou, zůstane otázka výsledného a odpověď sloučeného převezme, jen když výsledný čeká. Odpověď na otázku přes ID sloučeného se odmítne (`person_merged`), systémová nabídka otázky vede na výsledného; obě běží pod zámkem kontaktů jako krok.
- Krok místností (#1112): místnost sloučeného se přesune do místnosti výsledného a přesměruje na ni (`MoveMessages::redirect`, stejně jako přiřazení; místnost výsledného vznikne, když žádnou nemá). Anonymní místnosti přiřazené sloučenému vedou rovnou do místnosti výsledného, řetěz přesměrování má jeden krok a vrácení jejich přiřazení najde zprávy. Příjem a zařazení, které na zámek místnosti čekaly, jdou po zámku za přesměrováním (`RoomRecords::lockCurrent`). Událost `room.assigned` se nevydává, sloučení zapisuje `person.merged`. Autor zpráv sloučeného se přepíše na výsledného i mimo jeho místnost. Místnosti zamyká krok až po zámcích jádra, v pořadí podle ID člověka. Opakované doručení porovná lidi přes `PersonMerge::currentId`, takže neskončí `provider_message_conflict`; souhlas s odesláním zprávy platí z kterékoli místnosti, která do místnosti zprávy vede (`MessageApproval`, přesun A→B→C).

Upřesnění z implementace (#296, výmaz člověka):
- Maže akce `ErasePerson` (vždy na potvrzení; řemeslník nebo systém, zákazník nikdy). Co o člověku drží jiné domény, mažou kroky výmazu: rozhraní `ErasureStep` v registru `ErasureSteps`, každá doména svůj modul registrovaný pod `PeopleServiceProvider::ERASURE_STEPS`; jádro se podle domény nevětví. Krok dostane člověka ještě s identifikátory a ID všech, kteří se do něj sloučili (`PersonMerge::mergedInto`). Údaje samotného člověka vyprázdní jádro až po všech krocích, takže na pořadí kroků nezáleží. Všechno je jedna transakce, odmítnutí kroku ji vrátí celou.
- Po výmazu zůstane kostra: `erased_at`, `kind`, role, `reply_mode` a `contact_refused`. Prázdné osobní sloupce drží CHECK `persons_erased_empty_check`; nový sloupec s osobním údajem patří i do něj. Událost `person.erased` nese jen ID. Vystavené doklady výmaz nemění.
- Zápis přímo k vymazanému člověku odmítne stráž `UnmergedPerson` kódem `person_erased`, i sloučení s ním. K zakázce vymazaného zákazníka se stejně odmítnou jen tyto texty (`JobCustomer::lockForText` a `shareForText`: `SetJobSite`, `RenameJob`, `KeepEnquiryBrief`, `close_note`, poznámka v `AddJobContact`, `RememberMemory` se subjektem `job`, dohoda s rozsahem zakázky) a stejně znovuotevření uzavřené zakázky a odeslání nabídky, i k dokončené (`JobCustomer::refuseReopening`). Nový termín se odmítne `job_closed`. Bez kroku i stráže zatím zůstávají `notebook_entries.text` a `list`, `costs.description`, koncept předávacího protokolu a `quotes.decline_reason` (#1569). Příchozí a odchozí zpráva se kvůli výmazu neodmítá. Výmaz zamyká člověka `FOR UPDATE`, takže souběžný zápis počká a výmaz po zámku uvidí. Opakovaný výmaz nic nezmění (`erased: false`). Další zpráva z téhož čísla založí nového člověka.
- Paměť o člověku a o jeho zakázkách se smaže. Slova napřed zapomene `ForgetMemory`, tedy i ve vstupu `RememberMemory`, v poznámce od zákazníka a ve starších zněních u jiného subjektu; oprava, která patří k jinému subjektu, zůstane a odpojí se jí `supersedes_id`. Dohody s rozsahem člověka a jeho zakázek se smažou se všemi verzemi, platná skončí událostí `rule.ended`.
- Zakázkám vymazaného zákazníka zmizí adresa, místa z geocodingu, `close_note`, zápisy poptávky a poznámky kontaktních osob, název nahradí neutrální text (`JobsErasureStep`). U zakázek, kde je jen kontaktní osobou, zmizí jen poznámka kontaktu.
- Otevřené zakázky vymazaného se uzavřou podle `JobStatusPolicy::closingStatus()` (před domluvou `lost`, po ní `cancelled`) s důvodem `other`. Domluvený termín, který má ještě část před sebou, se zruší celý, i vícedenní práce uprostřed, a všechny čekající se uvolní (`AppointmentsErasureStep`); domluvený termín, jehož poslední část už začala, zůstane. Odeslané nabídky se odmítnou i u zrušené a dokončené zakázky (`QuotesErasureStep`), jinak by je šlo v portálu přijmout. Koncepty nabídek a dokladů zůstanou. Zákazníkovi ani řemeslníkovi kvůli tomu nic nejde: místnost i zakázka vymazaného je pro stráž `closed_subject` uzavřená a změna jeho termínu není zprávou pro řemeslníka (`ChangeNotices`).
- Zámky: člověk `FOR UPDATE` je první, kroky berou svoje až po něm. Kdo drží zámek kroku (kontakty), nesmí na člověka čekat ani cizím klíčem: nabídka otázky u soukromého kontaktu proto mazaného člověka přeskočí (`SKIP LOCKED`).

---

## 4. Zakázky, termíny a kalendář

```mermaid
erDiagram
  persons ||--o{ jobs : "zákazník"
  jobs ||--o{ appointments : ""
  appointments ||--o{ appointment_days : ""
  jobs ||--o{ job_contacts : ""
  jobs ||--o| measurements : ""
  measurements ||--o{ measured_areas : ""
  companies ||--o{ busy_times : "vlastník"
  companies ||--o{ absences : "vlastník"
  memberships ||--o{ busy_times : "pracovník"
  memberships ||--o{ absences : "pracovník"
```

| Tabulka | Klíčové sloupce | Invarianty |
|---|---|---|
| `jobs` [A] | `customer_person_id`, `title`, `job_site_address`, `status` (`JobStatus`), `status_overridden`, `close_reason`, `source_channel` | stav jen dopředu podle `JobStatusPolicy` (ADR 0014); koncové stavy se nemění |
| `job_billing_state` | `job_id`, `state` (`none`, `due`, `overdue`, `paid`), `amount_due` | **odvozená** z dokladů a alokací plateb; nikdy se nepíše ručně |
| `job_contacts` | `person_id`, `note` | kontaktní osoba je také `persons` |
| `portal_links` [A] | `job_id`, `person_id`, `token_hash char(64)`, `revoked_at` | odkaz do portálu (#34, ADR 0047): jedna zakázka a jeden příjemce (zákazník nebo kontaktní osoba); z tokenu v URL jen SHA-256, **UNIQUE `token_hash`** napříč firmami a CHECK tvaru otisku; platí do odvolání, dokud příjemce k zakázce patří a 90 dní po konci zakázky; firmu k tokenu najde jen funkce `find_company_id_by_portal_token` (vrací jen ID firmy); sloučení lidí převede odkazy na výsledného |
| `appointments` [A] | `job_id`, `kind` (`survey`, `work`), `state`, `proposed_by` (`customer`, `assistant`, `tradesman`), `hold_expires_at`, `hold_extended_at`, `end_reason` (`expired`, `unconfirmed`, `declined`, `released`, `withdrawn`, `original_cancelled`, `lost_collision`, `assignment_returned`, `cancelled`, `superseded`), `replaces_appointment_id`, `timer`, `timer_at`, `reminded_at`, `escalated_at`, `worker_user_id`, `version` | viz stavový automat 9.1; `kind = work` nesmí podržet parťák (zákazník smí přes odkaz; na SMS a v hovoru ho parťák předá řemeslníkovi); `hold_expires_at` je 12:00 dalšího pracovního dne, nejpozději začátek termínu; `hold_extended_at` je jediné prodloužení odpovědí „Ještě počkat“; nejvýš jeden čekající přesun domluveného termínu (částečný UNIQUE) |
| `appointment_days` | `appointment_id`, `worker_user_id`, `during tstzrange`, `local_date`, `state` (kopie stavu termínu, drží ji trigger) | **EXCLUDE** překryvu `during` pro jednoho pracovníka jen mezi domluvenými částmi; čekající části se navzájem neblokují (rozhodnutí zakladatele 3 v #27), čekající část přes domluvenou nevznikne (trigger pod zámkem pracovníka, kromě přesouvaného termínu). Obsazené časy hlídá kontrola kalendáře, ne databáze |
| `calendar_settings` [A] | `working_hours` (výchozí týdenní úseky), `survey_minutes`, `version` | nejvýš jedno firemní výchozí nastavení; délka zaměření je kladná |
| `calendar_member_working_hours` [A] | `membership_id`, `working_hours`, `version` | vlastní úseky člena přepisují firemní výchozí; `null` obnoví výchozí a zachová verzi; složený cizí klíč drží stejnou firmu |
| `busy_times` | `membership_id`, `during tstzrange`, `source` (`external_calendar`, `said`), `external_ref` | složený FK `(company_id, membership_id) → memberships(company_id, id)`; důvod se neukládá; zákazník vidí jen „obsazeno“ |
| `absences` [A] | `membership_id`, `during daterange`, `return_date`, `state` (`active`, `ended`), `version` | složený FK `(company_id, membership_id) → memberships(company_id, id)`; `return_date` je odvozený z horní hranice `during`; během nepřítomnosti scénář nabízí termíny až od `return_date` |
| `holidays` | `date`, `name` | české svátky jako data, sdílená tabulka bez RLS |
| `measurements` [A] | `job_id`, `waste_bp` (prořez v setinách procenta), `origin_ref` | výměru počítá deterministicky `MeasurementTotals` v PHP s golden fixtures (ADR 0042) |
| `measured_areas` | `name`, `length_mm`, `width_mm`, `area_mm2`, `perimeter_mm`, `door_count`, `door_width_mm` | délky v milimetrech, žádné floaty |

Výmaz účtu a zachování firemních dat řeší #73: `memberships.user_id` zatím výmaz uživatele omezuje a termíny se stále vážou na `(company_id, worker_user_id)`. Samotná vazba `membership_id` výmaz účtu zatím nezpřístupňuje.

`Availability::slots` počítá celá volná okna konkrétního člena: pracovní úseky bez obsazených časů, aktivních nepřítomností a čekajících či domluvených termínů. Rozsah dotazu slouží pouze jako filtr oken s neprázdným průnikem; výsledná okna se neořezávají. `CompanyCalendar` načte aktivní členství a nastavení v kontextu firmy a vyžádá povinné zdroje termínů, obsazena a nepřítomností pro celé místní dny dotazu, aby okna přesahující dotaz nepřehlédla obsazení. Snímek mimo své pokrytí nebo s neúplně pokrytým pracovním úsekem výpočet odmítne. Adaptéry #27, #79 a #80 musí dodržet oprávnění a soukromí; samotný výpočet ani porty neopravňují volajícího číst soukromá data.

Chybějící nastavení znamená `CalendarNotConfigured`: #75 se na pracovní dobu a délku zaměření při seznámení zeptá, výchozí hodnoty se nevymýšlejí. Typy `AppointmentKind` a `AppointmentState` převezme #27. Okna `[od, do)` jsou v UTC a nejsou rezervace; #27 musí před zápisem atomicky ověřit překryv. Konkrétní časy, adresy, geocoding i dojezdy řeší navazující #143.

---

## 5. Komunikace

```mermaid
erDiagram
  persons ||--|| rooms : ""
  rooms ||--o{ room_messages : ""
  room_messages ||--o| calls : ""
  room_messages ||--o{ attachments : ""
  users ||--o{ conversation_entries : ""
```

| Tabulka | Klíčové sloupce | Invarianty |
|---|---|---|
| `rooms` | `person_id`, `conversation_key`, `assigned_room_id`, `assigned_at`, `assignment_returned_at`, `assignment_return_settled_at` | jedna místnost na člověka bez ohledu na roli (**UNIQUE `(company_id, person_id)`**); místnost bez člověka (skryté nebo neplatné číslo) jedna na zprávu, nebo jedna na rozhovor u poskytovatele (**UNIQUE `(company_id, conversation_key)`**, klíč jen bez člověka) |
| `room_messages` [A] | `room_id`, `origin_room_id`, `excluded_from_turn`, `job_id` (kapitola, volitelně), `author_kind` (`customer`, `assistant`, `tradesman`), `initiated_by` (`assistant`, `tradesman`, `reply`, `handoff` = šablona předání a `reply_pending` = „ověřím to a ozvu se“ u karty schválení, odpovědi, které zprávy zákazníka nekryjí, #529; u návrhu ke schválení se určí při jeho vzniku), `author_person_id` (kontaktní osoba ≠ zákazník), `author_user_id` (člen firmy, který zprávu napsal sám; výloha podle něj podepíše zprávu jménem člena, zprávu parťáka jménem persony, #1211), `sender_identifier_id` (identifikátor autora, ze kterého příchozí zpráva přišla, číslo SMS nebo volajícího; odpověď SMS jde na něj, #1037; FK na `person_identifiers` `on delete set null (sender_identifier_id)`: po odebrání identifikátoru, `RemovePersonIdentifier`, zpráva zůstane v místnosti u autora bez odkazu a odpověď vezme jiné číslo člověka), `direction`, `channel` (`storefront`, `sms`, `email`, `phone`, `share`), `body`, `status` (viz 9.4, v kanálu `phone` i `unspoken`), `dispatch_after`, `held_until`, `send_window` (okno zahajovaných zpráv podle obsahu: `company`, `weekends`), `valid_until` (platí do; zpráva čeká nejdéle do něj, pak se stáhne `past_valid_until` bez „Poslat i tak?“), `local_date` (den zařazení, od převzetí den odeslání), `reply_to_id` (příchozí zpráva, na kterou odpovídá; bez FK), `status_reason`, `ai_disclosure`, `confirmed_at`, `limit_waiver` (kód důvodu stropu, který řemeslník pro jeden pokus prominul; stropy jsou moduly `OutboundLimit`, #1128), `retries_unknown` (čekající pokus opakuje zprávu `unknown`; „Vrátit“ ji vrátí do `unknown`, #752), `age_since` (od kdy se počítá stáří pokusu po „Poslat i tak“ u stropu, který má nové okno na vrácení, #752), `attempt`, `lookups`, `template`, `proposal_id`, `approved_by`, `provider`, `provider_message_id`, `idempotency_key`, `delivered_at`, `read_at` | **UNIQUE `(company_id, provider, provider_message_id)`** pro příchozí (v rámci firmy, upřesnění #22); pořadí v místnosti `(created_at, id)`, `created_at` s mikrosekundami; odchozí od parťáka je jen `reply_customer` po kontrole tvrzení, nebo šablona zprávy, v počtu podle invariantu odchozí zprávy (ADR 0041); při `persons.assistant_mode = silent` jen šablona předání; tiché hodiny a strop zpráv platí jen pro `initiated_by = assistant`; schválená odpověď na vzkaz z hovoru odejde jako `channel = sms` s `initiated_by = reply` a oknem na vrácení (ADR 0036); odpovídá se kanálem, kterým zákazník přišel, jiným jen když si o něj řekl (kanál určí model, #104) |
| `calls` | `message_id`, `recording_file_id`, `transcript`, `duration_s`, `outcome` (`handled`, `transferred`, `missed`, `private_message`), `ai_disclosed_at`, `recording_announced_at` | soukromý hovor se nenahrává (`recording_file_id` NULL) |
| `attachments` | `message_id`, `file_id` | |
| `conversation_entries` | `user_id`, `local_date`, `seq`, `kind` (`text_user`, `text_assistant`, `block`, `proposal_ref`, `proposal_outcome`, `step_ref`, `app_action`, `day_summary`, `dictation`), `body jsonb`, odkazy `proposal_id`, `step_id`, `turn_id` | rozhovor s parťákem; nikdy se nemíchá s `room_messages`; řádek patří firmě i jednomu uživateli (restriktivní RLS `company_user_owner`); diktát k místnosti má odkaz na místnost a zákazník ho nevidí |
| `files` | `object_id`, `subject_type`, `subject_id`, `retention_class`, `origin`, `announced`, `converted_at`, `conversion_failed_at` | vazba obsahu na subjekt a neměnnou retenční třídu; příchozí soubor čeká na antivirovou kontrolu (#160); nahraný obrázek po čisté kontrole převede job na JPEG (#1961): úspěch vymění `object_id` na JPEG právě jednou spolu s `converted_at` a původní obsah bez další vazby se smaže, selhání zapíše `conversion_failed_at` a originál zůstane (nejvýš jedno z obojího); jinak identita souboru nejde měnit (trigger) |
| `file_objects` | `storage_key`, `mime`, `size`, `sha256`, `status`, `scan_status` | fyzický objekt jednou pro stejný obsah v rámci firmy; výmaz poslední vazby maže i objekt; `scan_status` (`pending`, `clean`, `infected`, `unverifiable`) a `scan_signature` zapisuje antivirová kontrola ve frontě (#160), verdikt nejde přepsat; zavirovaný a neověřitelný obsah se smaže z disku |

Po přiřazení anonymní místnosti `assigned_room_id` směruje další zprávy stejného rozhovoru do místnosti člověka. `origin_room_id` uchová původní místnost zprávy při přesunu, aby opakované doručení šlo ověřit podle původní identity; zůstává prázdné u nepřesunuté zprávy. `excluded_from_turn` vylučuje přesunutou historii z nových tahů, nikoli z přeověření odchozích zpráv.

Upřesnění z implementace (#22):
- Příchozí zpráva jde jen přes `Inbox::receive(companyId, IncomingMessage, ?Actor)` (modul `Rooms`), mimo vnější transakci. Nejdřív jen čte: kanál, ID poskytovatele, lidé předaní adaptérem, odesílatel (`SenderIdentification`: známý, nový, vyřazený, skrytý) a opakované doručení. Pak dva samostatné příkazy: `ResolveSender` u nového odesílatele (agregát člověk), `ReceiveMessage` (agregát zpráva), ne vnořeně. Odmítnutí, vyřazení ani duplicita nic nezapíšou, ani osobní údaje do `action_invocations`.
- Místnost vzniká v příkazu zprávy (`RoomRecords`, zámek do konce transakce); není to samostatný agregát a nemá `version`. Patří člověku bez ohledu na roli; jak s ní parťák podle role zachází, řeší scénář (#28) a #132.
- Skryté nebo neplatné číslo (neplatné se zaloguje jen s kanálem a druhem) nikoho nezaloží a zpráva jde do místnosti bez člověka: podle `conversation_key` do místnosti téhož rozhovoru (`call_id`, vlákno mailu; uloženo jako `{kanál}:` a SHA-256 klíče, takže délka nevadí), bez klíče nebo s prázdným do vlastní. Zprávy různých neznámých lidí se tak nemíchají. Přiřazení k člověku přesune zprávy do jeho místnosti; sloučení lidí řeší #240 (`person_merges`).
- Opakované doručení se pozná podle `(provider, provider_message_id)` a navíc musí sedět kanál, druh autora, autor, místnost a otisk obsahu; jinak jde o kolizi ID a příjem odmítne `provider_message_conflict`. Globální unikát by pod RLS prozradil existenci zprávy jiné firmy, proto je v rámci firmy.
- Kontaktní osoba: `roomPersonId` určí místnost zákazníka, autorem je odesílatel. Adaptér ho smí předat jen s prokázaným původem (podepsaný token, vlastní směrování). Neznámá kontaktní osoba vznikne bez role zákazník. Neexistující člověk z adaptéru je odmítnutí `unknown_person` ještě před párováním.
- Příchozí zprávu píše `author_kind = customer` (zákazník i kontaktní osoba), nebo `tradesman`, když obsah od zákazníka vložil do místnosti řemeslník (sdílení, #85); `author_person_id` je vždy ten, kdo skutečně psal. `assistant` u příchozí zprávy příjem odmítne (`assistant_author`).
- `room_messages` má zatím `direction`, `author_kind`, `author_person_id` (kdo skutečně psal, `NULL` u skrytého čísla), `channel`, `body`, `provider`, `provider_message_id` a `version`. `status`, `initiated_by`, `dispatch_after`, `idempotency_key`, `delivered_at` a `read_at` přidá odchozí zpráva (#36). `job_id` přidá ticket, který založí tabulku zakázek, se složeným cizím klíčem.
- Kanál je modul za rozhraním `Channel` v registru `Channels` (`app/Domain/Rooms/Channels/<Kanál>`); CHECK `room_messages_channel_check` drží stejné hodnoty. Kanál říká, kterým druhem identifikátoru poskytovatel označí odesílatele (SMS a telefon číslem, e-mail adresou, výloha a sdílení žádným: odesílatele zná adaptér).
- Odesílatel, ze kterého nesmí vzniknout zákazník (soukromý kontakt, číslo řemeslníka a jeho lidí), se pozná modulem za rozhraním `SenderScreen` před párováním; jeho zpráva se do místnosti neuloží. Moduly (#237) jsou ve vlastních podsložkách `Rooms/Screening`:
  - `team_member`: číslo aktivního člena firmy. Telefony uživatelů jsou v `user_identities` pod uživatelskou RLS a příjem běží jen v kontextu firmy, proto se přes `Membership::userIdByPhone()` ptá úzké funkce `SECURITY DEFINER` `find_member_id_by_phone(text)`. Ta vrátí jen ID aktivního člena firmy z `app.company_id` s tímto ověřeným číslem; bez kontextu firmy a u člena jiné firmy nic.
  - `private_contact`: číslo, které člen výslovně potvrdil jako soukromé (`ContactClassifier::resolve`, #236). Rozhoduje jen člen, kterému patří číslo, na které odesílatel píše nebo volá; adaptér kanálu ho předá v `IncomingMessage::$recipientUserId` (u hovoru čtvrtý parametr `SenderIdentification::identify`). Bez něj filtr nikoho nevyřadí. Výsledek „nevím“ ani neoznačený kontakt telefonu zprávu nezastaví.
  - Vyřazená zpráva nic nezapíše (místnost, zprávu, člověka, `action_invocations`, událost) a do logu nejde obsah ani identifikátor (rozhodnutí zakladatele 2. 11. 2026). Platí to i pro pád kontroly: obraz API má `zend.exception_ignore_args=On`, takže stopa výjimky nenese argumenty volání (čísla, texty). Mezera zůstává u chyby databáze: `QueryException` má v textu SQL s dosazenými hodnotami, tedy i číslo odesílatele; skrytí hodnot v hlášení výjimek zatím není (#44). Výjimkou je jednorázová otázka z #236 u soukromého kontaktu, který je zároveň zákazník: ta zprávu nezastaví a zapíše se s vyprázdněným vstupem.


Upřesnění z implementace (#218):
- Rozhovor má každý člen firmy svůj. Řádek nese `company_id` i `user_id` se složeným cizím klíčem na členství `(company_id, user_id) → memberships`; vedle běžných politik firmy (`CompanyTable::enableRls`) má restriktivní politiku vlastníka (`CompanyTable::ownedByUser`), takže číst i zapisovat jde jen v `UserContext` uživatele, jemuž rozhovor patří, i když píše parťák nebo systém. Kolega ve stejné firmě rozhovor nevidí; bez uživatelského kontextu (zákazník, portál) do něj nikdo nezapíše.
- Odkazy jsou sloupce místo `refs`: `proposal_id` a `step_id` se složenými cizími klíči v rámci firmy, `turn_id` jen ID bez cizího klíče (tah je technický log s vlastní retencí, stejně jako u `assistant_steps`). Odkaz na místnost u diktátu přidá ticket diktátu.
- Druh záznamu je modul v registru (`App\Domain\Conversation\Kinds/<Druh>`), CHECK hlídá jen tvar jména. Modul říká, kdo záznam píše (řemeslník jen sám za sebe do vlastního rozhovoru, parťák a systém do rozhovoru kteréhokoli člena), jaký má obsah a odkazy a co z něj ukáže aplikace. Zatím `text_user`, `text_assistant`, `block` (jen druh bloku, sloty přinese #219), `proposal_ref`, `proposal_outcome` (výsledek karty z tahu nad místností u toho, kdo ji vyřídil, #802), `step_ref`, `app_action` (co řemeslník udělal sám v aplikaci, jen `event_id`, #2196); `day_summary` přinese #220.
- `seq` roste v rozhovoru uživatele napříč dny (přiděluje ho zápis pod zámkem rozhovoru) a slouží jako kurzor dočtení; `local_date` je den firmy při zápisu. Záznam se po zápisu nemění. ID smí vygenerovat telefon a je zároveň klíčem idempotence zápisu.
- Soukromí rozhovoru (kolega nevidí přes API ani RLS) platí pro `conversation_entries`. Zápis jde přes `Actions::run`, takže text zprávy je i ve vstupu příkazu `action_invocations.input`, kde platí jen RLS firmy; dnes ho žádné API nečte. Retence a výmaz osobních údajů (#73) ho musí redigovat spolu se záznamem rozhovoru.

---

## 6. Parťák: návrhy, kroky, pravidla

```mermaid
erDiagram
  rules ||--o{ rule_versions : ""
  rule_versions ||--o{ assistant_steps : "jednal podle"
  proposals ||--o{ assistant_steps : "vedl k"
  action_invocations ||--o| assistant_steps : ""
  companies ||--o{ autonomy_settings : ""
```

| Tabulka | Klíčové sloupce | Invarianty |
|---|---|---|
| `proposals` [A] | `type` (`notice`, `question`, `approval`; modul v registru), `subject_type/id` (modul v registru: `room`, `appointment`, `conversation`, `file`, `job` nad zakázkou z myšlení, #1158), `payload jsonb`, `payload_hash`, `status` (viz 9.3), `requires_signature`, `answered_by_device_id`, `answered_by_key_fingerprint`, `answer`, `answered_by`, `answered_at`, `signature`, `follow_up`, `follow_up_at`, `reminded_at`, `cancel_offered_at`, `withdrawn_at`, `outcome` (`approved`, `declined`, `answered`, `withdrawn`, `failed`), `settled_at`, `group_key`, `rule_version_id`, `idempotency_key`, `turn_id`, `tool_call_id`, `agent_version` | rozhodnutí `UPDATE … WHERE status IN ('pending', 'cancel_offered')`, první vyhrává; podpis se ověřuje proti `payload_hash` a klíči zařízení; **UNIQUE `(company_id, idempotency_key)`** (`turn:{turn_id}:{krok}:{index}`); pojistka proti opakování (#226): **částečný UNIQUE `(company_id, group_key)` `WHERE group_key IS NOT NULL AND status IN ('pending', 'cancel_offered')`**, druhý čekající návrh pod týmž klíčem `RaiseProposal` odmítne s `already_pending`; klíč otázky z tahu je otisk subjektu, druhu a přesného znění, nástupce při nahrazení klíč předchůdce převezme, když nemá vlastní |
| `assistant_steps` [A] | `kind` (`did`, `proposed`, `discarded`), `deferred_command`, `result`, `rule_version_id`, `proposal_id`, `action_invocation_id`, `turn_id`, `undoable_until`, `undone_at`, `local_date` | deník „Co udělala Bára“; zapisuje se jen přes `Steps::record`; vrácení je kompenzační příkaz |
| `action_invocations` | `actor_kind` (`tradesman`, `customer_link`, `assistant`, `system`), `actor_id`, `command_type`, `input jsonb`, `idempotency_key`, `outcome` (`pending`, `ok`, `rejected_hard_limit`, `rejected_signature`, `conflict`, `rejected`), `result jsonb` | **UNIQUE `(company_id, idempotency_key)`**; zapisuje i odmítnuté příkazy |
| `rules` [A] | `state` (`active`, `ended`, `disabled_auto`) | identita dohody (v kódu pravidlo); `disabled_auto` jen u volné věty po třech zahozených krocích v řadě, vynucené druhy se samy nevypnou (#433) |
| `rule_versions` | `rule_id`, `kind` (druh dohody), `params jsonb` (parametry druhu, ověří modul druhu), `scope_type` (`company`, `role`, `group`, `person`, `job`), `scope_id`, `canonical_sentence`, `origin` (`sentence`, `onboarding`, `template`, `proposal`, `person_merge`: verze přesunutá sloučením lidí, `origin_ref` na `person_merges`, #1111; `default`: výchozí dohoda od produktu při registraci, #1791), `origin_ref`, `confirmed_by`, `confirmed_at`, `valid_during tstzrange`, `supersedes_id`, `signed_key_fingerprint` (otisk klíče zařízení, které dohodu podepsalo; povolení peněz bez něj nevznikne, #1617) | **EXCLUDE `(company_id, kind, scope_type, scope_id WITH =, valid_during WITH &&)` jen pro druhy vynucené kódem** (#259); neměnné, nahrazení (jen téhož druhu na stejném rozsahu) ukončí `valid_during` staré verze a nesmaže ji |
| `rule_templates` | `trade` (obor, klíč), `kind`, `scope_type` (u oboru `company`), `params jsonb`, `canonical_sentence`, `position` | sdílená data oborů, bez RLS, aplikace jen čte; řemeslník potvrdí celou šablonu oboru jedním „ano“ (`AdoptRuleTemplates`) a z každého řádku vznikne dohoda firmy s původem `template` a `origin_ref` na řádek; šablonu, ze které firma dohodu kdy potvrdila, další potvrzení znovu nepřidá, ani když je dohoda mezitím upravená nebo ukončená (`EndRule`, #1616), takže ji nic nezdvojí ani neobnoví (čte přímo `rule_versions` s původem `template`); katalog z ADR 0032 nevzniká (#262) |
| `assistant_cues` [A] | `subject_type` (`room`, `job`, `company`), `subject_id`, `kind` (`event`: událost logu, kterou její typ označí jako podnět, `Cueing`; `timer`: vypršení lhůty agregátu zapsané jako událost, nebo odložený pokus o kartu srážky `{event_id}:collision_retry:{n}` po `appointment.requested` se srážkou, #352, nebo ráno dne návratu z nepřítomnosti `absence:{id}:return`, #1610; `revisit`: „podívej se znovu“ z dřívějšího tahu; `clock`: čas porady), `source_ref` (u porady `briefing:{morning|evening}:{datum}`), `due_at`, `batched_at` (začátek dávky), `wake_requested_at` (poslední probuzení zařazené do fronty; platí po dobu života jobu, pak se podnět smí probudit znovu, nejdéle 24 h po `due_at`), `status` (`pending`, `merged`, `thought`, `dropped`), `drop_reason` (`reduced_mode`, `subject_closed`, `briefing_missed`, `collision_settled`: srážku řeší karta, skončila, nebo ji nese novější událost; `collision_unresolved`: závěrečná kontrola srážky bez karty, řemeslník dostane oznámení; `absence_not_ending`: podnět dne návratu z nepřítomnosti, která byla ukončena nebo na kterou navazuje další, #1610), `merged_into`, `turn_id`, `local_date` | **UNIQUE `(company_id, kind, source_ref)`**: idempotence podnětu; tah bere čekající podněty pod zámkem subjektu, stráž může podnět sloučit do porady nebo zahodit s důvodem (ADR 0044) |
| `assistant_decisions` | druh (akce, `revisit_at`, nebo `stay_silent`), důvod z výčtu, poznámka, `revisit_at`, tah | myslící tah skončí právě jedním rozhodnutím; v deníku se mlčení skládá do jednoho řádku za den (ADR 0044) |
| `autonomy_settings` | `work_kind`, `scope_type`, `scope_id`, `level` (`ask`, `do_and_tell`, `alone`), `locked` | zamčené druhy (`invoice`, `price`, `discount`, `delete`) jen `ask`; konkrétnější rozsah vyhrává |
| `autonomy_offers` | `work_kind`, `evidence jsonb`, `answered`, `do_not_ask_until` | odmítnutí se pamatuje |

Samostatnost je po ADR 0044 po oblastech (termíny, peníze, zprávy), ne po druzích práce; `work_kind` v `autonomy_settings` a `autonomy_offers` změní #58 a #260.

Pevné hranice jsou kód, ne tabulka.

Podněty a rozhodnutí myšlení parťáka jsou podle ADR 0044; `watcher_firings` z ADR 0032 nevzniká a katalog pravidel chování taky ne. `rules` a `rule_versions` drží dohody (v aplikaci „dohoda“, v kódu `Rule`) se sloupci podle #259. Sloupce `assistant_decisions` doplní tickety myšlení (#192); `assistant_turns.trigger` níž zatím nezná podnět ani čas porady (doplní #192).

Upřesnění z implementace (#259):
- Dohodu potvrzuje jen řemeslník akcí `Rules\Actions\AgreeRule` (třída rizika „vždy na potvrzení“, parťák ji jen navrhne); `confirmed_by` je on a nemá cizí klíč na `users` (jako `proposals.answered_by`). Vznikne dohoda (`rules`, stav `active`) s první verzí, nebo s `supersedes` nová verze téže dohody, která nahradí platnou verzi téhož druhu na stejném rozsahu (jiný druh `supersede_other_kind`, jiný rozsah `supersede_other_scope`): stará dostane konec `valid_during` (okamžik nahrazení), nová od téhož okamžiku platí a odkazuje na ni (`supersedes_id`, nahrazena nejvýš jednou). Událost `rule.agreed` nese jen ID verze, druh, typ rozsahu, původ a `supersedes_id`. Ukončit dohodu bez náhrady jde akcí `Rules\Actions\EndRule` (#1616, také „vždy na potvrzení“): platná verze dostane konec `valid_during`, dohoda přejde do `ended` a zapíše se `rule.ended` (ID verze, druh, typ rozsahu); mezitím nahrazená verze je `rule_version_not_current`, už ukončená dohoda `rule_already_ended`. Totéž ukončení zapíše sloučení lidí, když u výsledného platí shodná vynucená dohoda, a nová dohoda, které starší dohoda téhož rozsahu odporuje. Šablonu oboru, ze které firma dohodu už měla, další potvrzení znovu nepřidá.
- Verze je neměnná: trigger `rule_versions_immutable` pustí jen ukončení otevřené platnosti se stejným začátkem. Mazání verzí trigger neblokuje: dohodu s rozsahem člověka nebo jeho zakázky (věta ho může jmenovat) smaže výmaz člověka celou i s verzemi (`RulesErasureStep`, #296) a kartám napřed odpojí `rule_version_id`.
- `params jsonb` (objekt) nese parametry druhu a ověří je modul druhu; `scope_id` je text: ID firmy, člověka nebo zakázky, jméno role (`PersonRole`) nebo skupiny (`PersonGroup`: `regular`, `new`). Člověk a zakázka jiné firmy jsou 404.
- Druh (`Kinds/<Druh>`) a typ rozsahu (`Scopes/<Typ>`) jsou moduly v registrech modulu `Rules`, CHECK jen tvar jména. Druh říká, jestli ho vynucuje kód, na kterých rozsazích smí platit, jaké má parametry a jakou výchozí větu bez dohody; rozsah svou konkrétnost a koho pokrývá. Dvě volitelné schopnosti druhu platí na každé cestě zápisu (review #1298 a #1302): druh `ComposesSentence` skládá kanonickou větu z parametrů sám (i výchozí) a věta volajícího se nečte (ADR 0032); druh `LocksBeforeAgreement` si před zápisem i ukončením (#295) vezme vlastní zámek, před řádkem a zámkem rozsahu té dohody (potvrzení šablon před ním drží svůj zámek a rozsahy dřívějších šablon, držitel zámku druhu ale zámky jiných dohod nebere). Zatím `never_initiate` (vynucený; parametr `forbids`, `false` = konkrétnější dohoda zákaz ruší, „Novákovi piš“) a `tone` (volná věta pro model, firma a člověk, výchozí „Zákazníkovi vykáš.“; tah ji čte jako data se zdrojem, tón firmy ve vrstvě 4 kontextu a dohodu pro člověka ve vrstvě 5, #408). Dále `free` (#261): volná věta řemeslníka mimo vynucené druhy, na každém rozsahu, bez parametrů a bez výchozí věty; kód ji nečte a jde do složky jako věta pro model. Vynucený `briefing_time` (#260 část a) je čas ranní a večerní porady: jen pro firmu, parametry `morning` a `evening` (místní čas H:i, ranní před večerním), bez dohody 07:00 a 18:00; poškozená uložená dohoda čtení shodí a zaloguje, výchozí čas tiše nevrátí. Dohoda je jediná pravda o čase porad (orchestrátor 21. 11. 2026, varianta A), žádné jiné nastavení ho nedrží; plánovač porad (`Briefings`) ho čte přes `RulesInEffect`. Vynucený `initiation_window` (#260 část a2) je okno zahajovaných zpráv: jen pro firmu, parametr `week` (týden ve tvaru pracovní doby, seřazený podle dne), kanonickou větu skládá kód (výslovně zakázaný den jmenuje). Dohoda je jediná pravda o okně (varianta A): zapisuje ji akce řemeslníka `SetInitiationWindow` (změna platnou dohodu nahradí, stejné okno nic nezmění) a každý zápis dohody o okně drží výhradní zámek nastavení odchozích zpráv; čte ji okno firmy `InitiationWindow`, bez dohody platí výchozí Po–Pá 8–18 a poškozená dohoda čtení shodí; zeď 22:00–06:00 dohoda neposune. Sloupec `outbound_settings.initiation_window` zanikl, v nastavení odchozích zpráv zůstala privilegia (`weekend_reminders`). Zbylý vynucený druh `autonomy` přidá #260 část c (po #58); `EXCLUDE` už má zmrazený seznam všech čtyř vynucených.
- Platnou dohodu druhu pro cíl (člověk, zakázka, role, skupiny) vrací `RulesInEffect::of`: nejkonkrétnější rozsah vyhrává, na stejném rozsahu novější verze; jen aktivní dohody v okamžiku dotazu. Druh, jehož dohody platí najednou (`stacks()`, volné věty), vrací `RulesInEffect::all` celé: každou verzi, která cíl pokrývá, od nejkonkrétnější a na stejném rozsahu od novější; složka myšlení je čte takhle a u každé uvede, od kdy platí, ať model u dvou odporujících pozná novější. Bez dohody vrátí výchozí větu se zdrojem `default` („výchozí, bez dohody“), nebo nic. Na vynucené dohodě se stejné úrovni nová dohoda odmítne `rule_conflict` s `conflicting_rule_version_id` (nabídka nahrazení); zápisy na stejném druhu a rozsahu řadí transakční zámek, `EXCLUDE` je pojistka. Odporující volné věty posoudí model (#261). Kontrola i `EXCLUDE` rozhodují jen podle platnosti verze, ne podle stavu dohody: ukončení dohody (`EndRule`, #1616) proto zavře `valid_during`. Všechny dohody firmy, které teď platí, s větou, původem, rozsahem a začátkem platnosti vrací `RulesInEffect::everything` (stejný dotaz „co platí“ jako `of`, `all` a `onScope`); nad ním čte oddíl Dohody v Šuplíku `RuleBook` (#262).
- Zakladatel 4. 11. 2026 potvrdil parametr `forbids` v `params` („Ano, parametr (Doporučeno)“) a pojmenovaný druh `tone` („A) Štítek tón (Doporučeno)“). Tvar `scope_id`, hodnoty skupin, pořadí na stejné úrovni podle novější verze a kódy odmítnutí přijal manažer (PR #442).

Upřesnění z implementace (#31):
- Návrh vzniká jen přes `Proposals::raise` (akce `RaiseProposal`), odpovídá se přes `Proposals::answer`, parťák ho stahuje přes `Proposals::withdraw` a řemeslník nabídnuté zrušení potvrzuje přes `Proposals::confirmCancel`, vše přes `Actions::run` s klíčem idempotence. Klíč návrhu z tahu je `turn:{turn_id}:{krok}:{index}` (`TurnKey`) a je zároveň klíčem příkazu: opakovaný tah vrátí uložený návrh, stejný klíč pro jiný obsah je `IdempotencyKeyConflict` a databáze klíč drží unikátní ve firmě.
- Druh návrhu (`Types/<Druh>`), navazující krok bez odpovědi (`FollowUps/<Krok>`), odložený příkaz schválení (`Commands/<Příkaz>`) a subjekt (`Subjects/<Subjekt>`) jsou moduly v registrech modulu `Proposals`. Druh určuje platný obsah a odpověď, jestli smí vyžadovat podpis, navazující krok a jak návrh dopadne. Hodnotu `type`, `subject_type`, `follow_up` a `assistant_steps.deferred_command` hlídá registr v jediné cestě zápisu, CHECK jen tvar jména `^[a-z][a-z_]{0,31}$` (`Named::PATTERN`, stejný hlídá registr); odebrat nebo přejmenovat modul jde jen s datovou migrací jeho řádků. Stav (`status`), výsledek (`outcome`) a druh kroku (`kind`) jsou jádro a CHECK mají celé. Registry dědí `App\Support\Registry\NamedRegistry` a druh s neregistrovaným navazujícím krokem je chyba při sestavení registru.
- Obsah: oznámení `{text}`, odpověď `{acknowledged: true}`; otázka `{text, options?}`, odpověď `{option}` z nabídnutých, nebo `{text}`; schválení `{text, command: {type, input}}`, odpověď `{decision: approve | decline}`. Souhlas je závazná odpověď: u `requires_signature` projde jen podepsaný (`AnswerSignedProposal`, `RequiresSignature`) a podpis se váže na `payload_hash` (jiný otisk = `payload_changed`); zamítnutí podpis nepotřebuje. `requires_signature` určí obsah: odložený příkaz, který mění peníze nebo nejde vrátit, ho vyžaduje sám (`DeferredCommand::requiresSignature`), příznak volajícího podpis jen přidá. `payload_hash` je SHA-256 (malá hex) kanonického JSON podle RFC 8785 (`App\Support\Json\CanonicalJson`). Zařízení podepisuje bajty UTF-8 kanonického JSON `{company_id, proposal_id, payload_hash, answer}` (`ProposalSignature::message`, `answer` = odpověď, jak ji telefon posílá); algoritmus a klíč zavedl #275 (ECDSA P-256 se SHA-256, ADR 0038). Odložený příkaz, který podpis vyžaduje, běží za řemeslníka, který souhlasil, a jeho vnitřní akce s `RequiresSignature` ověří tutéž zprávu s uloženým podpisem. Sdílené vektory pro telefon jsou v `packages/contracts/signatures`.
- Rozhodnutí: na návrh odpovídá jen řemeslník (`answer_by_tradesman`); `answered_by` nemá cizí klíč na `users`, aby výmaz účtu nic neblokoval (jako `action_invocations.actor_id`). Čekající návrh (`pending`) stahuje jen parťák, nabídnuté zrušení (`cancel_offered`) potvrzuje jen řemeslník; jiná kombinace je `withdraw_not_allowed`. Druhá odpověď nebo stažení rozhodnutého návrhu je odmítnutí `already_decided` („Už vyřízeno.“), ne konflikt verze.
- Navazující krok: při vzniku se uloží jméno a čas (`follow_up`, `follow_up_at`); příkaz `proposals:follow-up` (plánovač každou minutu) najde zralé návrhy napříč firmami úzkou funkcí `SECURITY DEFINER` `proposal_follow_ups_due` (vrací jen ID) a provede krok akcí firmy. Otázka: `remind_once` po 2 h (`reminded_at`, `proposal.reminded`). Schválení: `offer_cancel` po 24 h (`cancel_offered`); samo se neprovede ani nezruší, řemeslník ho dál schválí, nebo zrušení potvrdí (`confirmCancel`). Rozhodnutí krok odplánuje. Selhaný krok se zapíše (`follow_up_failures`) a odloží exponenciálně (`App\Support\Retry\Backoff`, společný s konzumenty logu); nahlásí se jen první selhání v řadě.
- Exekutor návrhů (`ProposalExecutor`) je konzument logu: na `proposal.raised` zapíše krok `proposed`; na `proposal.answered` provede odložený příkaz (klíč `proposal:{id}:command`) za aktéra, kterého zvolí modul příkazu (`DeferredCommand::actor`; jeho druh určuje vlastníka dat, příkaz nad daty uživatele běží za `Actor::user` toho, kdo souhlasil, a krok na jeho záznam neodkazuje), zapíše krok (`did`, když příkaz prošel; `discarded` u odmítnutého příkazu a u zamítnutí; odpověď na otázku či oznámení krok nemá) a akcí `SettleProposal` zapíše `outcome` (odmítnutý příkaz = `failed`) a vloží do subjektu událost `proposal.settled` (`subject_id`, `outcome`, `step_id`); na `proposal.withdrawn` krok `discarded` a `proposal.settled` s `withdrawn`. Každý zápis je samostatný příkaz s klíčem odvozeným z ID návrhu. Odložený příkaz běží v transakci konzumenta: jen krátká práce v databázi, žádný efekt mimo ni, nehází (odmítnutí vrací jako výsledek); výjimka vrátí celé vyřízení a událost se zpracuje znovu. Příkaz po krocích (`StepwiseCommand`, řetěz `chain` se dvěma odloženými příkazy, #352) provede po jednom kroku příkazu, každý ve vlastní transakci konzumenta s klíčem `proposal:{id}:command` a `proposal:{id}:command:{n}`; po kroku příkazu, za kterým další čeká, zapíše krok deníku `did` s příkazem kroku, jeho záznamem a pořadím (`result.step`, klíč `proposal:{id}:step:command:{n}`) a akcí `RecordCommandStep` událost `proposal.command_step_executed` (`step`, klíč `proposal:{id}:command:{n}:executed`); další krok příkazu provede až na tuto událost. Návrh vyřídí po posledním kroku příkazu, nebo po prvním, který neprošel (dřívější kroky platí, `outcome` je `failed`, krok deníku vyřízení nese `result.step` kroku, kterým provedení skončilo). Krokem řetězu smí být jen příkaz, který se hlásí (`ChainableCommand`), bez podpisu a bez schopnosti mimo `ChainCommand::SUPPORTED`.
- Odpověď zákazníkovi ke schválení je odložený příkaz `customer_reply` se vstupem `{initiated_by, reply, reply_to_input_id}` (`reply_to_input_id` je vstup místnosti, na který odpověď odpovídá, z tahu, který návrh založil; podle něj hranice vybere kanál, `null` = poslední příchozí zpráva). Vstup musí být příchozí zpráva místnosti návrhu, jinak návrh odmítne `invalid_payload`. Zmizí-li vstup do provedení (výmaz člověka, #73, smaže všechny jeho zprávy), hranice `CustomerOutbox` vrátí odmítnutí `input_gone`; místnost bez příchozí zprávy (u `reply_to_input_id = null`) `no_reply_channel`. Odmítnutí je výsledek se záznamem příkazu (`RefuseOutbound`), ne výjimka: návrh skončí `failed` a konzument `proposals.executor`, společný všem firmám, jede dál. Jinou zprávou se zmizelý vstup nenahrazuje. Patří jen k návrhu v místnosti (`invalid_subject`) a místnost bere ze subjektu návrhu. Původ `initiated_by` je v obsahu návrhu, takže ho kryje otisk i podpis; platí ale jen ten, který dovolí režim tahu návrhu (`Proposals\TurnOrigins`), `reply` jen s `reply_to_input_id`, jinak je zpráva `assistant` (rozhodnutí zakladatele 3. 11. 2026, review #186: „Kód podle vzniku“). Exekutor ho předá odchozí zprávě (#36) za parťáka (`Actor::assistant`) a se schvalujícím řemeslníkem (`approvedBy`), přes hranici `Rooms\Outbound\CustomerOutbox` a port `OutboundMessages` jako obsah `ApprovedReply` (stejnou cestou jako šablony z tahu, viz upřesnění #29). Odchozí zprávy (#36) ji v transakci exekutora jen zařadí; odešle ji dispečer po commitu.
- `turn_id` nemá cizí klíč záměrně (viz upřesnění #29), `subject_id` je polymorfní a ověří ho modul subjektu (`room`: místnost firmy, jinak 404). `answered_by_device_id` a `answered_by_key_fingerprint` (#516) říkají, které zařízení podepsaný souhlas potvrdilo: ID zařízení a otisk klíče, který podpis ověřil (SHA-256 veřejného klíče ve tvaru DER, malá hex; `SigningDevice` z `SignatureVerifier::verify`). Cizí klíč na `devices` nemají, protože odhlášené zařízení se maže i s klíčem; nepodepsaná odpověď je má prázdné. `rule_version_id` (#57) přidá ticket, který tabulku zavede; `undoable_until` a `undone_at` vrácení kroku (#66, #84).

Tahy parťáka, krystalizace a útrata jsou technické logy mimo `Actions::run` s RLS podle vzoru `model_calls` (ADR 0035, 0041, 0042):

| Tabulka | Klíčové sloupce | Invarianty |
|---|---|---|
| `assistant_turns` | `mode` (`tradesman`, `customer`, `phone`, `watcher`, `dictation`), `submode` (`background` u `watcher`, jinak NULL), `subject_type/id`, `trigger` (zpráva, diktát, událost, návrh), `agent_version`, `model`, `state` (`running`, `done`, `failed`, `cancelled`), součet tokenů a ceny, `error` | asynchronní tah (zámek subjektu v databázové cache) běží na subjekt nejvýš jeden; hovor řadí zámek na `call_id` (ADR 0036), diktát okna podle `seq` (ADR 0042); po retenci `model_calls` zůstane kostra (ADR 0040) |
| `assistant_turn_steps` | `turn_id`, pořadí, `kind` (`model_reply`, `gate_decision`, `tool_call`, `tool_result`, `proposal`, `event`), `model_call_id`, `action_invocation_id`, `proposal_id`, `tool_name`, `tool_call_id`, rozhodnutí brány nástrojů a důvod, `input_hash` (SHA-256 strukturovaného vstupu každého kroku volání) a `result_hash` (výsledku provedeného volání; odmítnuté ho nemá), podle nich brána odmítne třetí stejné volání se stejným výsledkem (#1275); po konci tahu se oba nulují, jsou to pseudonym osobních údajů (ADR 0040), `is_error`, `failure` (druh neúspěchu `finding` \| `formal` u chybového výsledku nástroje s vlastními pokusy; bez druhu = nález, #1716), `latency_ms` | žádné kopie vstupů a výstupů modelu; krok `model_reply` se zapíše před prvním nástrojem; klíče idempotence podle ADR 0041 |
| `dictations` | stav slotů (`prazdny`, `kandidat`, `ztuhly`, `nejasny`, `zamceny`), okna (`seq`), finální segmenty (`segment_id`, text, čas) | okna sériově podle `seq`, nejvýš 40 oken a 3 minuty; text segmentů má retenci obsahu `model_calls` a maže ho i výmaz člověka a firmy, kostra zůstane; odkaz na smazaný segment ukáže „zdroj smazán“ (ADR 0040) |
| `company_spend_days` | `local_date`, `mode` (režim tahu z kanonického požadavku; volání, které samo není tahem, i volání stranou uvnitř tahu jde pod svůj účel; #1135), `cost_microusd`, `estimated_calls`, `unknown_usage_calls`, `recovered_call_ids` | jen čísla a id volání dopsaných z fronty; mimo retenci a výmaz člověka, zaniká se smazáním firmy; zápis není best-effort |
| `geocoded_locations` | `place_id`, `latitude`, `longitude`, `expires_at` | paměť poloh z geocodingu po firmách (#816), bez textu adresy a dotazu; nejvýš 28 dní, maže `model:prune` pod retenční rolí; zaniká se smazáním firmy; výmaz kohokoli ve firmě smaže paměť celé firmy (ADR 0040, #296); zápis je best-effort a selhání nezahodí odpověď poskytovatele |

Upřesnění z implementace (#29):
- `assistant_turns` a `assistant_turn_steps` zapisuje jen deník tahu (`App\Domain\Assistant\Internal\TurnJournal`) spojením `pgsql_log` v krátké transakci za firmu tahu; čtou se hlavním spojením pod RLS. Aplikace kroky jen připisuje; u tahu smí ve firmě v kontextu měnit jen sloupce stavu (`state`, `attempts`, `error`, `fallback_reason`, `model`, součty, `updated_at`, `reopened_at`; sloupcové právo přes `CompanyTable::enableUpdatableLogRls`) a skončený tah už nezmění (trigger `assistant_turns_finished`). Jedinou výjimkou je jednorázový zápis `reopened_at`: při vrácení přiřazení se zastavila odpověď tahu, jeho vstupy zase čekají na odpověď a kurzor nezodpovězených vstupů ho přeskočí (#479); mazat nesmí, maže retenční role (#96 bod 1). Žádný plánovaný úklid: kostra zůstává po retenci `model_calls` (ADR 0040), tahy člověka smaže jeho výmaz (#73).
- Tah: `mode`, `subject_type`/`subject_id` (modul subjektu, dnes `room`), `trigger`, vstupy `after_input_id` (výlučně) až `last_input_id` (včetně) v pořadí subjektu (prázdné jen u tahu z podnětů, `trigger = event`, který vstupy ze zpráv nebere: jeho vstupy jsou podněty s jeho `turn_id`; hlídá CHECK `assistant_turns_last_input_check`, #1093), `agent_version` (otisk vrstev 1–3 kontextu), `model` a součty `input_tokens`, `output_tokens`, `cost_microusd` z `model_calls` volání tahu (přičtou se v transakci kroku `model_reply`; `cost_microusd` čte smyčka i vynucená odpověď před každým voláním modelu tahu proti stropu útraty tahu režimu, `TurnBudget` a `assistant.turn_budget`, #1273; volání stranou uvnitř tahu, např. kontrola tvrzení nebo volání z nástrojů, do součtu nepatří a strop je nevidí, volání mimo ceník má v součtu 0 místo odhadu útraty firmy, TODO #196), `attempts` (kolikrát tah vzal job), `fallback_reason` (důvod zálohy, kterou tah skončil ve smyčce, `TurnLoop::fallBack`, i když skončil jako hotový; prázdný, když zálohou ve smyčce neskončil; poslední pojistky mimo smyčku, `AssistantTurns::lastResort` a tah ukončený po selhané záloze od `HANDOFF_ATTEMPTS` převzetí, ho nepíšou a důvod nechají jen v `error`). Nezodpovězené vstupy subjektu v režimu jsou ty po `last_input_id` posledního skončeného tahu téhož režimu (i neúspěšného, ne znovuotevřeného); tah jich vezme nejvýš 20 nejstarších, zbytek další tah. Pořadí místnosti stojí na zámku místnosti při zápisu zpráv a na čase z hodin databáze (`room_messages.created_at` plní trigger `clock_timestamp()` a přepíše i čas zadaný aplikací, `RoomTimeline`; model po zápisu čas načte z databáze). Čas zprávy od poskytovatele (import historie) patří do vlastního sloupce, třeba `sent_at`, který přidá ticket s importem; do `created_at` ne. Částečný unikátní index drží na subjektu nejvýš jeden tah ve stavu `running`. Myslící tah (`watcher`) začíná z podnětů (`Starts/Cue/CueStart`, #1093): nejdřív se založí tah `trigger = event`, pak pod zámkem subjektu zabere čekající podněty akcí `TakeCues` s klíčem `cues:take:{turn_id}` (převzatý tah po pádu dostane tytéž); nezabere-li žádný, skončí bez modelu; po tahu jde další job, čekají-li další podněty. Tah z podnětů, který selhal dřív, než podněty zabral, nevynuluje kolo řetězu selhání (`TurnStart::took`, `RecoverAssistantTurn::next`) a plánovač takový podnět nebudí (`WakeCue`), dokud řetěz může žít (`RecoverAssistantTurn::chainSeconds()`: součet zpoždění kol a lhůta opakování), takže strop kol platí pro podnět; po tomto okně plánovač začne nový řetěz od kola 0, i když řetěz skončil tiše. Nový podnět z konzumenta začne od nuly hned. Lhůta opakování jobů tahu (`RetriesAfterDelay`) se počítá od chvíle, kdy zpožděný job začne platit. Rozpracovaný tah jiného režimu, o který se stará jeho job (zapsal se v posledních `retry_after` workerů a nejdelším backoffu fronty jeho režimu), job tahu nepřebírá ani nic neposílá (job toho režimu už existuje a vezme ho sám), jen se vrací do fronty jako při obsazeném zámku; starší, opuštěný tah převezme jako dřív (navazující tah ho dál dokončí sám).
- Tah nezůstane `running` navždy a předáním končí i tah, který selhal. Řemeslník se o selhání dozví předáním, když ho jde založit; když nejde ani opakovaně, tah skončí `failed` s chybou `handoff_failed` (trvalá stopa na tahu) a logem `critical` s `company_id` a `turn_id` (upozornění provozu je #119). Selže-li tah, job dostane výjimku `TurnFailed` s ID tahu a pokusem. Job, který vyčerpal pokusy (`failed()`), pošle úklid `RecoverAssistantTurn` pod stejným zámkem subjektu:
  - s ID tahu ukončí zálohou `retries_exhausted` jen ten tah a jen když pořád běží v tomtéž pokusu (`attempts`); nový ani převzatý tah neukončí;
  - bez ID tahu (job vypršel ve frontě, `MaxAttemptsExceededException`) běžící tah neukončí, jen pošle job, který ho převezme. Po prvním vypršení si zapamatuje hranici nezodpovězených vstupů (`until_input_id`, poslední z nich) a bez předání zkusí jeden nový tah (job s kolem 1 a hranicí); teprve když pro tytéž vstupy vyprší i ten (druhé vypršení) a žádný tah neběží, zapíše nezodpovězené vstupy do hranice jako tah, který hned skončí `failed` zálohou `not_started` bez volání modelu: řemeslník dostane předání `turn:{turn_id}:handoff`, zákazník šablonu předání, kurzor se posune a tytéž vstupy už nevezme jiný tah (předání se nepřekrývají). Novější vstupy, které samy nevypršely, dostane normální tah (job kola 0). `retryUntil` jobu (10 minut) platí i pro čekání ve frontě, takže je zároveň mez, za kterou se fronta po výpadku musí dočerpat: když to nestihne ani job kola 1, vznikne vlna `not_started`. Brání se jí počtem workerů front tahů (`assistant`, `watcher`, podle `TurnMode::queue()`), ne kódem;
  - selže-li i úklid, poslední pojistka (`failed()` úklidu) bez tahu zapíše `critical` a pošle job se zpožděním; s tahem vezme zámek subjektu bez čekání a tah ukončí `failed` s jednoduchým předáním (důvod a rozsah vstupů, klíč `turn:{turn_id}:handoff:last-resort`). Drží-li zámek jiný worker, pošle job, který tah převezme; nejde-li založit ani jednoduché předání, tah nechá běžet a pošle job dalšího kola se zpožděním;
  - kolo (`round` v `RunAssistantTurn` a `RecoverAssistantTurn`) počítá řetěz selhání před založením tahu i po něm: každé další poslání jobu po selhání má kolo o jedno vyšší a zpoždění 2^kolo minut, nejvýš hodinu (jediná funkce `RecoverAssistantTurn::delayAfter`). Od stropu kol (8, `ROUNDS = HANDOFF_ATTEMPTS`) se další job neposílá a zůstane log `critical` s `company_id`, subjektem, kolem a rozsahem nezodpovězených vstupů (`after_input_id`, `last_input_id`); vstupy počkají na další podnět. Nový podnět (příchozí zpráva) i dokončený tah s čekajícími vstupy začíná od kola 0;
  - kdyby se úklid ztratil, další job po 5 převzetích (`attempts`, počítá databáze) tah místo obnovy ukončí zálohou `resume_limit`;
  - strop koloběhu: od 8. převzetí (`MAX_ATTEMPTS + 3`) tah skončí `handoff_failed`, když předání nejde založit (když předání vzniklo a selhala až šablona zákazníkovi, tah skončí důvodem zálohy, ne `handoff_failed`), takže místnost se neucpe a další vstup založí nový tah. Strop 5, strop 8, strop kol 8 a zpoždění jsou výchozí hodnoty z implementace (volba agenta, zakladatel je nestanovil). Heartbeat ani plánovaný úklid nejsou.
- Záloha je jediné místo (`TurnLoop::fallBack`) s důvodem z enumu `FallbackReason` a modulem důvodu (`Fallbacks/<Důvod>`: jestli tah skončí `failed` a jestli dostane zprávu zákazník): `tool_limit` (pojistka kol jádra `TurnRounds`: 25 odpovědí modelu tahu ve všech režimech, #1274), `turn_budget` (tah vyčerpal strop útraty tahu svého režimu, `TurnBudget`; model tahu se už nezavolá, ani vynuceně, volání stranou ano; jako `tool_limit` skončí hotový a zákazník dostane šablonu předání, #1273), `retry_limit` (režim vrátil k přepsání víc odpovědí, než pustí `TurnLoop::MAX_RETURNED_ANSWERS`, #923), `unfinished_reply` (odpověď modelu neskončila řádně ani po výtce: useknutá limitem délky, odmítnutá, nad kontextovým oknem, u řemeslníka i prázdná bez bloku; důvod zastavení čte `UnfinishedReply` z konce režimu, #1712), `no_customer_reply`, `no_decision` (myslící tah bez rozhodnutí ani po vynuceném volání, #1094), `unrecoverable_record`, `retries_exhausted`, `resume_limit`, `inputs_gone`, `not_started`, `daily_turn_cap` a `over_daily_turn_cap` (denní strop tahů na zákazníka, #235), `reduced_mode` a `over_reduced_mode` (úsporný režim nebo tvrdý strop útraty, #1121). Pořadí: nejdřív řemeslník dostane předání, potom režim pošle zákazníkovi šablonu, kterou určí modul důvodu (`TurnFallback::customerTemplate()`: šablona předání, u `reduced_mode` potvrzení příjmu; `turn:{turn_id}:final`), potom tah skončí. Jestli zákazník šablonu dostane (`customer_notified`), se určí předem z modulu důvodu a z režimu (vstup, na který odpovídá, a napojené odchozí zprávy); odmítnutí odchozích zpráv je výsledek zapsaný do logu, ne výjimka.
- Tah bez modelu: před prvním voláním modelu se zeptá registr pojistek (`Skips/<Pojistka>`, `TurnSkip`; kterých režimů a podnětů se týká, ví jen pojistka); pojistka, která vrátí důvod, ukončí tah rovnou zálohou s tím důvodem a model se nezavolá. Pojistky v pořadí registrace: úsporný režim (`ReducedModeSkip`, #1121: tahy `customer` a `phone`, které spustil zákazník, model nevolají, když je firma v úsporném režimu s jakýmkoli důvodem nebo útrata za měsíc dosáhla tvrdého stropu; navazující tah se slovy řemeslníka běží s modelem; potvrzení příjmu dostane zákazník jednou za den firmy: první tah dne skončí `reduced_mode` (zákazník potvrzení, řemeslník předání), další tahy téhož dne `over_reduced_mode` (zákazník nic, řemeslník předání); den rozhoduje potvrzení z jiného tahu, které v místnosti zůstalo (`RoomMessage::keptTemplate`, bez vrácených, stažených a nedoručených), ne pořadí tahů; šablona předání ze záloh úklidu (`retries_exhausted`, `not_started`) se nepočítá), pak denní strop tahů na zákazníka (`DailyTurnCap`, 40, K10; v úsporném režimu ho předejde úsporný režim, aby zákazník nad stropem nedostal druhou zprávu dne). Denní strop: počítají se tahy `customer` a `phone` nad místností v den firmy, které spustil zákazník (navazující tah ne); 41. tah dne skončí `daily_turn_cap` (zákazník šablonu předání, řemeslník předání), každý další `over_daily_turn_cap` (zákazník nic, řemeslník předání). Pořadí tahu se počítá z tahů založených před ním (`(created_at, id)`), takže převzatý tah dopadne stejně. Hovor se počítá jako jeden tah `phone`; začátek hovoru se ptá `DailyTurnCap::reached()` (#1047).
- Obsah otázky (`question`) je modul v registru obsahů (`Types/Question/Contents/<Obsah>`) s diskriminátorem `kind`: věta parťáka `{kind: text, text, options?}`, předání `{kind: handoff, …}`. Předání je otázka s klíčem `turn:{turn_id}:handoff` a obsahem jen z odkazů: `reason`, `after_input_id`/`last_input_id` (kdo co chtěl), `pending_tools` (volání poslední odpovědi modelu bez výsledku, i bez rozhodnutí brány: co se mělo stát), `customer_notified`; odpověď `{text}`, bez odpovědi jedno připomenutí. Pod klíčem vznikne nejvýš jednou; další pokus s jiným důvodem ho bere jako hotové. Data ve starém tvaru (otázka bez `kind`, `customer_reply` bez `reply_to_input_id`) zastaví migraci `guard_proposal_payloads` s počtem řádků; převod se nepíše, protože takové návrhy mimo vývoj nevznikly.
- Krok: `seq` v tahu; `seq` kroku `model_reply` je „krok“ v klíči `turn:{turn_id}:{krok}:{index}`, kroky nástroje nesou `reply_seq` a `tool_index` (rozhodnutí brány i výsledek nejvýš jednou na volání, unikátně). `gate_decision` je jméno modulu rozhodnutí (`execute`, `reject`), CHECK hlídá jen tvar jména. Strop volání režimu platí i uvnitř jedné odpovědi: volání nad zbývající rozpočet a v režimu bez paralelních volání každé další volání odpovědi brána odmítne (`ToolGate::refuse`, krok `gate_decision: reject`). `tool_call` a `event` zatím nikdo nezapisuje.
- Odchozí zprávy parťáka zákazníkovi mají jeden port na #36, `Rooms\Outbound\OutboundMessages`, a jednu hranici `Rooms\Outbound\CustomerOutbox`, kudy jde šablona z tahu (`MessageTemplate`) i odpověď schválená návrhem (`ApprovedReply`); volný text port nebere. Hranice určí kanál, personu a oznámení AI: nese ho první zpráva parťáka v kanálu místnosti, posouzeno podle pořadí zpráv místnosti (u odpovědi na vstup jen zprávy před ním), ne podle hodin. Persona (jméno, rod) je za portem `Company\Persona\AssistantPersonas`; do #75 jméno z `companies.assistant_name` a rod žena jako výchozí hodnota (volba agenta; rod a jméno z předvoleb bude v nastavení asistenta, #75). Kanál odpovědi určí jen hranice: kanál vstupu, na který odpovídá (bez něj poslední příchozí), převedený modulem kanálu (`Channel::replyVia`), takže na hovor jde odpověď SMS (ADR 0036).
- `proposals.turn_id` cizí klíč na `assistant_turns` nemá záměrně: tah je technický log s vlastní retencí a výmazem (ADR 0035, 0040, #73), návrh je doménový agregát. Cizí klíč by buď blokoval mazání logu retenční rolí, nebo by smazání logu měnilo doménová data (`set null`, `cascade`). Odkaz drží jen pořadí zápisu: tah je commitnutý dřív, než z něj vznikne návrh.

---

## 7. Peníze

```mermaid
erDiagram
  jobs ||--o{ quotes : ""
  quotes ||--o{ quote_revisions : ""
  quote_revisions ||--o{ quote_lines : ""
  quote_revisions ||--o| quote_approvals : ""
  jobs ||--o{ documents : ""
  documents ||--o{ document_lines : ""
  documents ||--o{ payment_allocations : ""
  payments ||--o{ payment_allocations : ""
  documents ||--o{ dunning_notices : ""
  jobs ||--o{ costs : ""
  jobs ||--o| handover_protocols : ""
```

| Tabulka | Klíčové sloupce | Invarianty |
|---|---|---|
| `price_list_items` [A] | `name`, `unit` (pevný seznam #123; bez `bm`), `unit_price`, `vat_code`, `state` (`confirmed`, `unconfirmed`, `retired`), `origin` (`dictation`, `conversation`, `manual`, `photo`) | **UNIQUE `(company_id, name, unit)` `where state <> 'retired'`** (částečný index, #525); vyřazená položka (`retired`) zůstává kvůli historii a dokladům, nejde ji vrátit, jen přidat stejný název a jednotku znovu jako novou položku; počet použití (v kolika nabídkách s odeslanou verzí položka je) se počítá dotazem z `quote_lines.price_list_item_id`, sloupec nemá (#1295); `0 ≤ unit_price ≤ 2^53 − 1`; základ ceny je `companies.price_basis`; parťák zákazníkovi říká jen `confirmed` |
| `price_list_photos` | `file_id`, `sha256`, `reading jsonb` | co model přečetl z fotky staré faktury nebo nabídky (#63): UNIQUE `(company_id, sha256)`, stejný obsah se podruhé nečte; do ceníku jdou jen úplné řádky v základu ceny firmy, nečitelný řádek zůstává jen tady; výmaz s fotkou řeší #73 |
| `vat_rates` | `code`, `rate_bp`, `valid_during daterange` | sdílená data; sazba se vybírá podle DUZP |
| `quotes` [A] | `job_id`, `state` (`draft`, `sent`, `accepted`, `declined`, `expired`, `withdrawn`), `version`, `decline_reason` | stav podle poslední odeslané verze, kterou vidí zákazník (`draft` = ještě nikdy neodešla); rozpracovaná úprava ho nemění; `declined` nastaví zákazník přes odkaz, `withdrawn` řemeslník stažením odeslané nabídky (#1541, #1542); `decline_reason` je nepovinný důvod zákazníka, vyplněný jen ve stavu `declined`, neprázdný a nejvýš 1000 znaků (CHECK), nové odeslání ho smaže; upravit nejde jen `accepted`, odmítnutou, staženou nebo prošlou jde upravit a poslat znovu jako novou verzi; nabídku, která nikdy neodešla, jde smazat i s konceptem; odeslání vždy s podpisem zařízení; vícepráce = další `quotes` u zakázky; příkazy kontrolují očekávanou verzi pod zámkem kořene |
| `quote_revisions` | `quote_id`, `revision_no`, `price_basis`, `currency`, `taxable_date`, `payment_method`, `totals jsonb`, `valid_until`, `sent_at` | UNIQUE `(company_id, quote_id, revision_no)`; nejvýš jeden koncept (`sent_at is null`) na nabídku (částečný unikátní index); koncept se mění na místě, editace odeslané verze vytvoří další koncept s číslem +1; verze bez položek neodejde; po odeslání trigger zakáže UPDATE i DELETE včetně odemčení; identita a příslušnost verze se nemění; aplikace nemá TRUNCATE |
| `quote_lines` | `revision_id`, `position`, `name`, `quantity numeric(12,3)`, `unit`, `unit_price bigint` (`±(2^53 − 1)`, záporná u slevy), `currency`, `vat_code`, `vat_rate_bp`, `vat_mode`, `origin` (`price_list`, `measurement`, `said`), `price_list_item_id` | název do 500 znaků; položka ceníku jen u původu `price_list` (CHECK) a jen téže firmy (složený FK); pojmenované CHECKy jednotky, původu a stavu nabídky hlídá test souladu s kódem; původ a pořadí každé položky; snapshot sazby a součtů dává `DocumentTotals`; po odeslání trigger zakáže INSERT/UPDATE/DELETE, položku nelze přesunout k jiné verzi; zámek rodiče serializuje položky s odesláním |
| `quote_approvals` | `revision_id`, `approved_via` (`portal`, `message`), `approved_at` | váže se na verzi (ADR 0006) |
| `number_series` | `doc_type` (modul `DocumentTypes`), `year`, `next_no`; plánované `format`, `format_locked` | **UNIQUE `(company_id, doc_type, year)`**; řada vznikne prvním vystavením v roce, číslo se bere pod `FOR UPDATE` v transakci vystavení, takže rollback číslo vrátí a díra nevznikne (žádná sekvence); vlastní řada pro každý typ: zatím faktura a dobropis, záloha a daňový doklad k platbě jako další moduly; trigger dovolí jen začátek `next_no = 1` a posun o jedna, identitu nezmění a řadu nesmaže (#48); jiný začátek řady (přechod firmy z jiného systému) by zavedla vlastní akce s rozhodnutím zakladatele |
| `documents` [A] | `job_id`, `doc_type`, `state` (`draft`, `issued`), `version`, `series_id`, `number`, `issued_at`, `original_document_id` (dříve plánované `credit_note_for_id`), `taxable_date date`, `price_basis`, `supplier_snapshot`, `buyer_snapshot`, `totals jsonb` (snapshot), `seal_no`, `seal_hash`, `prev_seal_hash`; plánované `due_date date`, `locale`, `template_version`, `pdf_file_id`, `pdf_sha256`, `retain_until`, `processing_restricted` | **UNIQUE `(company_id, series_id, number)`**, **UNIQUE `(company_id, seal_no)`**; koncept nemá řadu, číslo, `issued_at`, snapshot ani pečeť, vystavený má všechno (CHECK `documents_issue_check`, `documents_snapshot_check`); řada musí být téhož typu (složený FK `(company_id, series_id, doc_type)`); koncept jde smazat i s položkami a v řadě nic nechybí; typ, který opravuje jiný doklad (dobropis), odkazuje na vystavený doklad opravovaného typu téže zakázky; doklad vzniká jen jako koncept a trigger `protect_document` po `issued` zakáže každý UPDATE i DELETE včetně návratu do konceptu; při vystavení trigger ověří, že rok řady je rok `issued_at` v pásmu firmy, že číslo řada vydala (`number < next_no`), že doklad má položky a že `seal_no` a `prev_seal_hash` navazují na poslední doklad firmy; odložený trigger na `number_series` při commitu ověří, že za každým posunem řady je doklad; pečeť je SHA-256 kanonického JSON (JCS) dokladu s položkami zřetězená přes `prev_seal_hash` (FK na `seal_hash` téže firmy), `job_id` v ní není; stav úhrady se sem **nepíše** (#48) |
| `document_lines` | `document_id`, jinak jako `quote_lines` | stejné CHECKy jako `quote_lines` (název, jednotka, původ, meze ceny); položku ceníku smí nést položka původu `price_list` i `said` (řečená cena položky z ceníku, #1224); trigger `protect_document_line` po vystavení dokladu zakáže INSERT/UPDATE/DELETE a položku nejde přesunout k jinému dokladu; zámek rodiče serializuje položky s vystavením (#48) |
| `payments` [A] | `amount`, `received_on date`, `source` (`bank`, `manual`), `said_at`, `bank_ref`, `payer_note` | `manual` = „řemeslník řekl“; původ v UI |
| `payment_allocations` | `payment_id`, `document_id`, `amount` | součet alokací na dokladu ≤ jeho celková částka; součet alokací platby ≤ platba |
| `document_billing_state` | `document_id`, `state`, `paid_amount`, `overdue_since` | odvozená |
| `dunning_notices` [A] | `document_id`, `stage` (1–3), `state` (`proposed`, `queued`, `sent`, `cancelled`), `message_id`, `paid_check` (`asked`, `confirmed_unpaid`) | bez banky: před každou upomínkou otázka „zaplatil?“ |
| `costs` | `job_id` (null = režie), `file_id` (UNIQUE s firmou, fotka účtenky), `origin` (`receipt_photo`, `spoken`), `supplier`, `description`, `purchased_on date`, `total bigint`, `currency`, `vat_amount`, `unclear_fields jsonb`, `needs_clarification` (generovaný), `cancelled_at`, `version` | náklad firmy a účtenka (dříve plánovaná `receipts`, `treatment` zrušen): účtenka není doklad řemeslníka; CHECKy původu, částek (`1…2^53 − 1`, DPH nejvýš částka) a měny, účtenka z fotky má vždy soubor; zrušení je stav (`cancelled_at`), mazání zakáže trigger `require_action_for_delete`; `version` posouvá výslovně každá akce nad nákladem (ADR 0038), `CorrectCost` ji hlídá; jistou zakázku, částku, datum či popis opravuje `CorrectCost`, nejasné doplňuje `ClarifyCost` |
| `handover_protocols` [A] | `job_id`, `work_summary`, `reservations`, `signature_file_id`, `signed_at`, `pdf_file_id` | podpis = zakázka dokončená |

Jednotky ceníku, nabídky a dokladů jsou pevný výčet `Unit` (#123): m, m², m³, ks, bal., h, den, kg, t, l, paušál, km, kpl a role. Kód jednotky nepřevádí; počítá se jen v jednotce položky; neznámou řečenou jednotku parťák vyjasní otázkou. Nákupní seznam v Zápisníku má vlastní volnou jednotku.

Exportní mapování (hodnota → značka → kód): `metre` → m → MTR; `square_metre` → m² → MTK; `cubic_metre` → m³ → MTQ; `piece` → ks → H87; `package` → bal. → XPK; `hour` → h → HUR; `day` → den → DAY; `kilogram` → kg → KGM; `tonne` → t → TNE; `litre` → l → LTR; `lump_sum` → paušál → LS; `kilometre` → km → KMT; `set` → kpl → SET; `roll` → role → XRO. Kódy vycházejí z [UN/ECE Rec 20](https://unece.org/trade/documents/2021/06/uncefact-rec20-0); XPK a XRO jsou kódy Rec 21 PK a RO s předponou X podle [číselníku Peppol](https://docs.peppol.eu/poacc/billing/3.0/2022-Q4/syntax/ubl-invoice/cac-InvoiceLine/cac-Price/cbc-BaseQuantity/unitCode/). [ISDOC 6.0.2](https://isdoc.cz/6.0.2/doc/isdoc.pdf) má `InvoicedQuantity/@unitCode` jako volitelný řetězec; uvedené kódy volíme pro interoperabilitu, ISDOC je tím nepředepisuje.

---

## 8. Zápisník a log událostí

| Tabulka | Klíčové sloupce | Invarianty |
|---|---|---|
| `notebook_items` [A] | `type` (`shopping`, `task`, `reminder`), `text`, `quantity`, `unit` (pro nákup volná), `job_id`, `due_at`, `recurrence` (RRULE), `context_hint` (`in_car`, `near_shop`), `origin`, `origin_ref`, `done_at` | připomínka má `due_at`; úkol ne; nákup může vzniknout z výměry |
| `domain_events` | `id`, `company_id`, `seq bigint identity`, `tx_id xid8`, `occurred_at`, `local_date`, `type`, `schema_version`, `aggregate_type`, `aggregate_id`, `actor_kind`, `actor_id`, `direct`, `causation_id` (→ `action_invocations`), `correlation_id`, typované vazby `job_id`, `person_id`, `document_id`, `payload jsonb` | append-only (REVOKE UPDATE/DELETE); payload bez osobních údajů; `direct` = aktér jednal bez stropu verdiktu, takže u řemeslníka ne příkazem schválené karty (#2196); `tx_id`, čas a den doplní databáze, `occurred_at` s mikrosekundami (`timestamptz(6)`, #1294); konzumenti čtou v pořadí `(tx_id, seq)` pod `pg_snapshot_xmin` (ADR 0038, #11); `correlation_id` a typované vazby přidají tickety, které je zavedou |
| `event_consumers` | `name`, `last_tx_id`, `last_seq`, `failed_seq`, `failures`, `retry_at` | globální kurzor na konzumenta; po prvním selhání odloží příslušnou firmu a pokračuje (#128) |
| `event_consumer_blocks` | `company_id`, `consumer`, `last_tx_id`, `last_seq`, `failed_seq`, `failures`, `retry_at`, `status`, `internal_error` | odložený firemní kurzor; události firmy se doženou v pořadí a transakčně s účinkem, přehled neobsahuje payload |
| `erasure_ledger` | `person_id`, `requested_at`, `executed_at`, `scope` | opakovatelný výmaz po obnově zálohy (bez RLS, privilegovaná role) |
| `marketing_suppressions` | `identifier_hmac` | odhlášení z obchodních sdělení přežije výmaz |

Indexy logu: `(company_id, seq)`, `(company_id, job_id, seq)`, `(company_id, document_id, seq)`, `(company_id, local_date)`, `(tx_id, seq)` pro konzumenty.

---

## 9. Stavové automaty

### 9.1 Termín

Rozhodnutí zakladatele 3. 11. 2026 jsou doslova v #27 (ticket a dva komentáře k review PR #185).

```mermaid
stateDiagram-v2
  [*] --> awaiting_tradesman: parťák podržel zaměření nebo práci, zákazník podržel (odkaz)
  [*] --> awaiting_customer: řemeslník nabídl
  awaiting_tradesman --> agreed: řemeslník potvrdil
  awaiting_customer --> agreed: zákazník potvrdil
  awaiting_tradesman --> released: lhůta, řemeslník odmítl, zákazník stáhl svou žádost, zrušený původní (přesun), nebo prohraná srážka
  awaiting_customer --> released: zákazník odmítl, řemeslník uvolnil (odpověď „Uvolnit“), prodloužená lhůta, začátek termínu bez potvrzení, nebo zrušený původní (přesun)
  awaiting_customer --> awaiting_customer: řemeslník odpověděl „Ještě počkat“ (lhůta se jednou prodlouží)
  awaiting_tradesman --> awaiting_customer: řemeslník navrhl jiný čas
  awaiting_customer --> awaiting_tradesman: zákazník navrhl jiný čas
  agreed --> cancelled: kterákoli strana zrušila, nebo ho nahradil potvrzený přesun (superseded)
  released --> [*]
  cancelled --> [*]
  agreed --> [*]
```

Invarianty:
- `agreed` vyžaduje potvrzení obou stran; kdo čas navrhl, potvrzuje za svou stranu (parťák za zákazníka).
- Parťák bez povolené oblasti termínů nepřevede termín do `agreed` (pevná hranice). Zaměření i práci podrží z volného času v kterémkoli kanálu, i na SMS a v hovoru; bez povolení podržení čeká na řemeslníka (rozhodnutí zakladatele 5. 11. 2026, #444; dřívější „práci nepodrží, na SMS nebo v hovoru ji předá“ z review #185 neplatí). Zákazník smí podržet i práci přes odkaz.
- Parťák a zákazník vybírají jen z kalendáře a jen čas, který začíná po lhůtě; řemeslník volí čas sám.
- Lhůta `hold_expires_at` je 12:00 dalšího pracovního dne firmy (svátky se přeskočí), nejpozději začátek termínu.
- Termín čekající na řemeslníka se po lhůtě uvolní. Termín čekající na zákazníka se po lhůtě sám neuvolní: časovač zapíše událost `appointment.hold_expiring` (3 h před lhůtou, a když mezi tím a lhůtou okno připomínky neotevře, na začátku posledního otevřeného okna před lhůtou; když tento okamžik při plánování už nastal, včetně nabídky na dnešek, nebo okno do lhůty neotevře, událost ani připomínka nevznikne a časovač jen naplánuje eskalaci, #229), z níž zákazník dostane jednu připomínku (v okně zahajovaných zpráv, #36; posílá ji myšlení Báry, #231), a po lhůtě vznikne otázka řemeslníkovi „Uvolnit, nebo ještě počkat?“. Připomínka ani otázka nepřijdou po začátku termínu. Termín čekající na zákazníka se začátkem vždy uvolní (`unconfirmed`) a řemeslník dostane oznámení: s otázkou i bez ní (lhůta končila začátkem, výpadek plánovače) a ať řemeslník odpověděl kdykoli. Nic nevisí.
- „Ještě počkat“ lhůtu jednou prodlouží, nejpozději do začátku termínu; pozdní odpověď narazí na uvolněný termín. Když zákazník nepotvrdí ani pak, termín se uvolní sám (`unconfirmed`) a řemeslník dostane oznámení; druhá otázka nepřijde. Délka je dočasná do myšlení Báry (zakladatel chce variabilní délku a připomínání oběma stranám): 12:00 dalšího pracovního dne od odpovědi.
- Oznámení řemeslníkovi o změně termínu, kterou neudělal on ani parťák (krok zákazníka, uvolnění `unconfirmed` i `expired`), dává myšlení Báry (`notify_tradesman` nad řádkem `appointment_changes` s větou z `ChangeNotices`, #231). Kód ho založí jen za podnět, který stráž zahodí (úsporný režim) nebo sloučí do porady (tvrdý strop útraty, denní strop tahů): pojistka `CoversSkippedCue` (`SkippedChangeNotice`) s klíčem `appointment:{id}:notice:{event_id}` (rozhodnutí orchestrátora k review #1344, S1). Konzument oznámení už není.
- Domluvený termín 10 minut po konci poslední části zapíše událost `appointment.ended` (#229); stav se tím nemění.
- Otázka řemeslníkovi nese verzi termínu a odpověď ji předá akci: stará odpověď po novém čase skončí konfliktem verze a otázky ke staršímu času parťák stáhne.
- Přesun domluveného termínu je nový termín s `replaces_appointment_id`, který čeká na druhou stranu; původní platí, dokud přesun nepotvrdí. Potvrzený přesun původní zruší (`superseded`) v téže transakci (schválená výjimka z ADR 0038). Nejvýš jeden čekající přesun na termín.
- Zrušení = nechci: se zrušeným původním termínem (kteroukoli stranou) se čekající přesun uvolní (`original_cancelled`) a otázka k přesunu se stáhne. Chce-li zákazník nový čas, podrží ho znovu.
- Dvě podržení stejného času se navzájem neblokují; o srážce navrhne parťák v myšlení řemeslníkovi řešení kartou `collision_resolution` (kdo čas dostane a nanejvýš jeden jiný čas pro druhého, `other_time` nástroje `propose_collision_resolution`). Když jiný termín ten čas dostane (je domluvený), podržení, které prohrálo, se uvolní hned (`lost_collision`); nabídku jiných časů zákazníkovi přinese pravidlo Hlídače v samostatném ticketu. Otázky k termínu, který už nečeká, parťák stáhne.

### 9.2 Zakázka (dvě osy, ADR 0014)

```mermaid
stateDiagram-v2
  [*] --> enquiry
  enquiry --> quoted
  enquiry --> agreed
  quoted --> agreed
  agreed --> in_progress
  in_progress --> done: předávací protokol nebo „hotovo“
  enquiry --> lost
  quoted --> lost
  agreed --> cancelled
  in_progress --> cancelled
```

Stav úhrady (`none → due → overdue → paid`, zpět na `due` při víceprácích) je odvozený zvlášť.

### 9.3 Návrh

```mermaid
stateDiagram-v2
  [*] --> pending
  pending --> answered: odpověď (u schválení s platným podpisem, je-li vyžadován)
  pending --> withdrawn: parťák stáhl (realita se změnila)
  pending --> cancel_offered: 24 h u schválení bez odpovědi
  cancel_offered --> withdrawn: řemeslník potvrdil zrušení
  cancel_offered --> answered
  answered --> [*]
  withdrawn --> [*]
```

Schválení nikdy nevyprší do „schváleno“. Otázka se připomene jednou (po 2 h), pak jen ve večerním shrnutí. Stažení z `pending` dělá parťák, z `cancel_offered` řemeslník potvrzením zrušení. Po `answered` i `withdrawn` návrh vyřídí exekutor (`outcome`, `settled_at`, událost `proposal.settled`).

### 9.4 Odchozí zpráva

```mermaid
stateDiagram-v2
  [*] --> queued: dispatch_after = teď + okno na vrácení
  queued --> undone: řemeslník vrátil
  queued --> unknown: řemeslník vrátil nový pokus po „Poslat znovu?“ u unknown (#752)
  queued --> dispatching
  queued --> withdrawn: převzetí stáhlo (strop, přeověření, stáří, zavřené okno)
  withdrawn --> queued: řemeslník řekl „Poslat i tak?“ (resend_message)
  unknown --> queued: řemeslník řekl „Poslat znovu?“ (resend_message, nový pokus)
  queued --> unspoken: telefon, další /turns s replaces_seq
  queued --> sent: telefon, další /turns bez replaces_seq nebo /end
  dispatching --> sent: poskytovatel potvrdil
  dispatching --> unknown: timeout
  unknown --> sent: dohledáno u poskytovatele
  unknown --> failed: dohledáno, neodešlo
  sent --> delivered
  sent --> failed: vrácený e-mail, nedoručená SMS
  delivered --> read
```

SMS se z `unknown` nikdy neposílá znovu bez dohledání. Převzetí k odeslání (`queued → dispatching`, pod zámkem místnosti, ADR 0035 výjimka) kontroluje tiché hodiny a zeď, stáří ve frontě (e-mail 24 h od chvíle, kdy mohl odejít), přeověření a strop (jen `initiated_by = assistant`; počítá odeslané, `dispatching` a `unknown` podle dne odeslání v `local_date`) a předřadí oznámení AI (`ai_disclosure`). Zprávu, která neprojde, stáhne (`withdrawn`, důvod ve `status_reason`); otázku řemeslníkovi (`initiated_limit`, „Poslat i tak?“) založí konzument události stažení. Potvrzený pokus (`confirmed_at`, okamžik odpovědi řemeslníka) stáří znovu nezastaví a přeověření u něj počítá jen události po `confirmed_at` (#685). Odpověď tahu na hovor se neposílá psaně (`spoken_in_call`, #45). Okno na vrácení mají jen mail a SMS, i u nového pokusu po „Poslat znovu“ a „Poslat i tak“ (#752); zpráva do výlohy a v hovoru má `dispatch_after = teď` (ADR 0041). V kanálu `phone` zpráva nejde přes `dispatching`: dohraná odpověď přejde do `sent`, když přijde další `/turns` bez `replaces_seq` nebo `/end`; `unspoken` (nevysloveno) je odpověď, kterou hlasová vrstva zahodila, protože volající mluvil dál (`replaces_seq`); zůstává v historii a jako vyslovená se nepočítá (ADR 0036, návrh §2.2).

### 9.5 Doklad

```mermaid
stateDiagram-v2
  [*] --> draft
  draft --> issued: IssueDocument (číslo, snapshot, pečeť)
  draft --> [*]: smazání konceptu
  issued --> issued: jen přibývají alokace plateb a události
```

Oprava vystaveného dokladu = nový doklad typu dobropis s `credit_note_for_id`.

### 9.6 Verze pravidla (dohody)

```mermaid
stateDiagram-v2
  [*] --> proposed: z věty, seznámení, šablony, nebo návrhu parťáka (i po třech stejných pokynech, #433)
  proposed --> active: řemeslník potvrdil kanonickou větu
  proposed --> [*]: odmítnuto
  active --> ended: nahrazeno novou verzí nebo zrušeno
  active --> disabled_auto: 3× v řadě zahozené kroky (jen volná věta, #433)
  disabled_auto --> active: zapnuto větou
```

---

## 10. Invarianty, které musí testovat databáze, ne jen aplikace

1. Odkaz na záznam jiné firmy nejde uložit (složené cizí klíče).
2. Bez nastaveného `app.company_id` v transakci dotaz nic nevrátí a zápis selže.
3. Vystavený doklad a jeho položky nejde změnit ani smazat (trigger).
4. Dvě čísla dokladu v jedné řadě nejsou stejná (UNIQUE).
5. Dva domluvené termíny jednoho pracovníka se nepřekrývají (EXCLUDE) a čekající část nevznikne přes domluvenou (trigger pod zámkem pracovníka); čekající podržení se navzájem neblokují a podržení, které srážku prohrálo, se po domluvení vítězného uvolní (#27).
6. Dvě platné verze dohody téhož druhu vynuceného kódem na stejné úrovni rozsahu se nepřekrývají (EXCLUDE).
7. Tentýž příkaz se stejným klíčem se neprovede dvakrát (UNIQUE na `action_invocations`).
8. Tatáž příchozí zpráva od poskytovatele se neuloží dvakrát (UNIQUE).
9. Tentýž zdroj nezaloží podnět k zamyšlení dvakrát (UNIQUE na `assistant_cues`, ADR 0044).
10. `domain_events` nejde měnit ani mazat aplikační rolí.
11. Součet alokací na dokladu nepřekročí jeho částku (trigger nebo deferred constraint).

## 11. Otevřené k ověření

- Golden fixtures výpočtu dokladů ověří účetní před pilotem (ADR 0039).
- Retenční lhůty mimo daňové doklady (protokoly, schválení nabídek, komunikace) potvrdí právník (ADR 0040).
- Hranice nejstarší rozpracované transakce u konzumentů logu ověřit zátěžovým testem.

### Kontakty (#236 A)

Telefon počítá HMAC-SHA256 nad UTF-8 normalizovaným E.164 podle registru `IdentifierTypes` (region firmy, výchozí CZ). Klíč má 32 bajtů: `HMAC-SHA256(master_secret, "remeslobot:contacts:v1:" + company_uuid + ":" + user_uuid)`, UUID malými písmeny. `GET /companies/{company}/contacts/key` vrací přihlášenému aktivnímu členovi pouze jeho klíč v hex; telefon ho před HMAC dekóduje. Hlavní tajemství je jen `CONTACTS_MASTER_SECRET` v prostředí, nejméně 32 náhodných bajtů. Bez něj klíč nelze získat. Odpověď klíče má `Cache-Control: no-store, private`. Rotace je TODO(#236).

`GET /companies/{company}/contacts` vrací stav a verzi. `PUT` posílá `access`, `added`, `removed`, `version` a volitelné `reset`. Dávka smí mít nejvýš 10 000 hashů v každém seznamu; větší seznam se rozdělí do dávek s postupně vrácenou verzí. Reset je pouze v první dávce. Synchronizuje jen řemeslník sám (`Actor::tradesman`), parťák za něj ne. Každý zápis má klíč idempotence a očekávanou verzi; 409 vyžaduje načíst stav a znovu poslat plný aktuální seznam s resetem. Každá úspěšná dávka vyprázdní vstupy dřívějších dávek člena, ve vstupech zůstane nejvýš ta poslední. Přechod `all` → `limited` vždy zahodí staré hashe; dávka přidává celý sdílený výběr. `none` smaže hashe i historické vstupy synchronizace člena, včetně odmítnutých pokusů; auditní kostra zůstává a starý vstup už nelze přehrát.

Kontakty člověka maže krok výmazu `ContactsErasureStep` (#296), dokud má člověk ještě telefonní identifikátory; samostatně ho za systém spouští `ErasePersonContacts`. Pro každého člena firmy, který nějaké hashe drží, samostatně odvodí HMAC uložených E.164 (`ContactKeys::hash`) a odstraní odpovídající hashe. Historické dávky synchronizace člena vyprázdní plošně, protože obsahují i dříve odebraná čísla; jiné firmy zůstanou beze změny. Verze synchronizací posune, aby rozpracovaná stará dávka výmaz nevrátila. Samotný výmaz člověka ani jeho dalších údajů tento šev neprovádí.

### Rozlišení kontaktů (#236 B)

`contact_privacy` drží výslovné soukromé označení: `user_id`, `hmac`, UNIQUE `(company_id, user_id, hmac)`. Je nezávislé na cache synchronizace, takže reset ani delta neodvolají ruční potvrzení. `contact_questions` drží jednu otázku pro dvojici člen–člověk: `user_id`, `person_id`, `use_for_work` (`null` čeká, `true` pracovní, `false` soukromý), UNIQUE `(company_id, user_id, person_id)`. Obě tabulky mají firemní i uživatelskou RLS a složené FK; otázka odkazuje na člověka téže firmy.

`ContactClassifier::resolve($phone, $ownerUserId)` je serverový šev pro #237, v kontextu firmy bez uživatele. Rozhoduje jen člen, kterému číslo patří (číslo, na které zákazník volá nebo píše); kontakty ostatních členů výsledek neovlivní (zakladatel 21. 11. 2026). Volá ho filtr odesílatelů `private_contact` (#237); vlastníka dodá adaptér kanálu v `IncomingMessage::$recipientUserId` (vazbu čísla firmy na člena přinese adaptér SMS #37 a hovorů #45). Číslo normalizuje existujícím `IdentifierTypes`, hash spočítá klíčem vlastníka (`ContactKeys::hash`) a porovná jen s jeho hashi. Pravidla jsou moduly v registru, které se vzájemně vylučují: potvrzené soukromé; pracovní při známém člověku nebo úplném přístupu, když nic nečeká na rozhodnutí; jinak nevím. Samotný neoznačený kontakt telefonu bez člověka je nevím. Vlastník bez aktivního členství o čísle nic neví: známý člověk je pracovní, neznámé číslo nevím. Vlastník bez přístupu ke kontaktům nemá hashe z telefonu, ale jeho ruční označení soukromých čísel a odpovědi na otázky platí dál (zakladatel 20. 12. 2026, #1634). Neplatné číslo odmítne normalizátor, neklasifikuje ho jako pracovní.

Soukromý člověk v roli zákazník nabídne vlastníkovi čísla přes akci jednu trvalou otázku; opakované rozlišení ji nenabídne znovu. Nabídnutí otázky si vstup v záznamu příkazu vyprázdní vždy, i když otázka nevznikne (vlastník mezitím není aktivní člen), a odmítnutím nikdy nekončí; chybné volání (systém odpovídá za řemeslníka) je `LogicException` a nezapíše nic. Verzi synchronizace neposouvá, jen ohlásí `contacts.changed` se stávající verzí; totéž odpověď. Ruční označení verzi posouvá a vrací, aby souběžná starší dávka dostala 409. Zrušení označení smaže čekající otázku k člověku, který už žádné označené číslo nemá. Čekající otázky se načítají přes `GET /companies/{company}/contacts/questions`, vlastní odpověď přes `PUT .../questions/{person}`. Soukromé označení mění jen řemeslník sám přes `PUT .../privacy`; parťák ani systém ho automaticky nezapnou. Odpověď je jednou na člověka, i s více čísly.

Odebrání přístupu smaže jen hashe kontaktů z telefonu; ruční označení a otázky člena zůstanou (zakladatel 20. 12. 2026: „Smazat jen otisky z telefonu (Doporučeno)“, #1634). Výmaz člověka smaže odpovídající ruční hashe a jeho otázky, ostatní soukromá označení zachová. Vstupy ručního označení a odpovědí se vyprazdňují spolu se vstupy synchronizace; opakování takového požadavku se stejným klíčem po pozdější synchronizaci proto vrátí 422 `idempotency_key_reused` (změna už proběhla, telefon načte stav, #238). Napojení na zprávy, hovory a skutečné zobrazení otázky patří #237/#238; tato doména neukládá obsah příchozí komunikace.
