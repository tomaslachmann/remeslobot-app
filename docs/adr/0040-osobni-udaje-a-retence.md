---
status: accepted, upřesněno ADR 0041 a 0042
---

# Osobní údaje mimo log událostí, retenční třídy a omezení zpracování dokladů

V payloadu událostí (ADR 0038) nejsou osobní údaje: jen ID a fakta, žádný volný text, jména, čísla ani adresy. Hlídá to schéma payloadu a test. Kde se osobním údajům v neměnném záznamu nejde vyhnout, používá se kryptoshredding (klíč per člověk, výmazem klíče data zmizí). Pro jistotu existuje i řízená redakce logu privilegovanou rolí s událostí `redacted`.

Výmaz zákazníka (čl. 17 GDPR) člověka anonymizuje a smaže zprávy, nahrávky a přepisy (i v úložišti), paměť, fotky mimo doklady a hashe kontaktů (pseudonym je pořád osobní údaj). Výmaz zasáhne i eval sadu z reálných záznamů. Vystavené doklady se odběratelem a pečetí zůstávají 10 let od konce období plnění (čl. 17(3)(b) GDPR, § 35 ZDPH; u neplátců stejná lhůta jako bezpečná volba), ale dostanou **omezení zpracování** (čl. 18): nevidí je model ani hledání v šuplíku, jen export.

Retence je data: retenční třídy (daňové doklady 10 let, předávací protokoly a schválení nabídek po dobu právních nároků, komunikace do výmazu nebo stanovené doby od posledního kontaktu, logy volání modelu krátce) a `retain_until` na záznamech. `erasure_ledger` umožní výmaz zopakovat po obnově ze zálohy. Odhlášení z obchodních sdělení (zákon 480/2004 Sb.) si nechá minimální záznam, aby se člověk znovu neoslovil.

Upřesnění implementace souborů (#146): stejný obsah se v rámci firmy ukládá do jednoho fyzického objektu; samostatné záznamy drží subjekt a od vzniku neměnnou retenční třídu. Produkční úložiště je lokální disk se soukromým kořenem sdíleným procesy aplikace. Příchozí soubor čeká na antivirovou kontrolu (#160); čistý soubor je dostupný oprávněnému uživateli, zavirovaný zůstává skrytý. Přístup modelu řeší extrakce (#105). Neúplný zápis i výmaz objektu mají trvalý stav a lze je obnovit. Retenční třídy a jejich lhůty se budou zapisovat do ticketů navazujících agend; výmaz nezaregistrované třídy se odmítne. Implementace zároveň nepovoluje uložení s neznámou třídou a bez rozhodnuté politiky nedovolí výmaz. Výmaz osobních údajů a redakci záznamů příkazů s otisky řeší #73.

Upřesnění kontroly virů (#160, rozhodnutí zakladatele u #146 a #160): příchozí obsah zkontroluje ClamAV na stejném serveru (soubor server neopustí) ve frontě a verdikt zapíše `Files::recordScan`. Obsah od systému je podle #146 čistý. **Retence:** zavirovaný obsah se hned po verdiktu smaže z disku; záznamy souboru a jeho vazeb zůstanou (skryté) podle své retenční třídy a řemeslník dostane upozornění s názvem viru. Obsah, který kontrola nedokáže prohlédnout celý („soubor nešlo ověřit“), se nemaže, jen se natrvalo skryje. Výpadek kontroly obsah nezpřístupní; kontrola se třikrát opakuje a po vyčerpání pokusů přijde upozornění, nové nahrání téhož obsahu ji spustí znovu. Databáze virů se aktualizuje jen v nočním okně údržby, během kterého se ukládání souborů (nahrávání i systémové) odmítá.

## Consequences

- Smazání účtu řemeslníka (spec, příběh 144) nesmaže doklady hned: řemeslník je správce s povinností archivace, takže dostane export, potvrzení a ochrannou lhůtu, teprve pak se data smažou.
- Každý nový typ události musí mít schéma payloadu, které test kontroluje proti seznamu zakázaných polí.
- Výmaz osobních údajů v záznamech příkazů (`action_invocations.input`, `result`) je redakce (UPDATE vlastníkem nebo privilegovanou rolí), ne DELETE: na příkaz odkazují události v logu (`causation_id`, ADR 0038), které zůstávají.
- Záznamy volání modelu (`model_calls`, ADR 0035) drží celé přepisy promptů a odpovědí, tedy osobní údaje, nejvýš 30 dní + 1 h (strop retence i čas záznamu určuje databáze, prošlé záznamy maže `model:prune` každou hodinu) a mažou se s firmou (`on delete cascade`). Výmaz osobních údajů firmy je proto zahrne i před uplynutím retence.
- Tahy parťáka a jejich kroky (`assistant_turns`, `assistant_turn_steps`, ADR 0041) drží jen odkazy a rozhodnutí brány nástrojů, obsah je v `model_calls`. Po retenci záznamů volání z nich zůstane kostra bez obsahu pro deník a statistiky; výmaz člověka maže tahy s jeho subjektem. Agregát útraty firmy (`company_spend_days`) drží jen čísla, retenci ani výmazu člověka nepodléhá a zaniká se smazáním firmy.
- Obsah návrhů (`proposals.payload`, `answer`, ADR 0041) drží text pro zákazníka a odpovědi řemeslníka, tedy osobní údaje, a zatím nemá retenci ani redakci při výmazu člověka. Je to dluh pro #73: retenční třída obsahu návrhu a redakce `payload`/`answer` (otisk `payload_hash` a kostra návrhu zůstanou pro deník).
- Zakázky (`jobs.title`, `job_site_address`, `jobs.close_note`, `job_contacts.note`) drží osobní údaje, tedy dluh pro #73 stejně jako obsah návrhů: retenční třída, redakce při výmazu člověka a při výmazu firmy; `title` a adresa zůstanou jen jako kostra nebo se vyprázdní.
- Věta o změnách z tahu (`conversation_change_sentences`, #461) jmenuje lidi, ale je to jen cache: jeden řádek na rozhovor člena firmy, který se přepisuje a dá se kdykoli znovu složit (do té doby platí věta z kódu). Smaže se s uživatelem i firmou. Vazbu na člověka nemá a podle jména hledat nejde (ADR 0041), takže výmaz člověka funguje jen plošně: při výmazu kohokoli ve firmě se smaže cache vět celé firmy. Stejně tak text věty ve vstupu příkazu (`action_invocations.input` u `KeepChangeSentence`, až 20× denně na rozhovor): nemá ID člověka, bez výmazu v něm zůstává neomezeně a výmaz kohokoli ve firmě musí redigovat vstup všech `KeepChangeSentence` firmy. Záznam volání modelu `change_sentence` nemá vazbu na subjekt, takže ho výmaz člověka podle subjektu nenajde a do té doby platí jen retence `model_calls`. Dluh pro #296 a #298.
- Diktáty (`dictations`, ADR 0042): text segmentů má stejnou retenci jako obsah `model_calls` a po ní zůstane kostra bez textu; výmaz člověka i smazání firmy ho smaže hned. Návrh nebo tvrzení `tradesman_said`, které na smazaný segment odkazuje, zůstane a ukáže „zdroj smazán“.


### Uživatelské záznamy akcí (#100)

Účet, přihlašovací identity, zařízení a `user_action_invocations` patří uživateli. Jejich výmaz či redakci provede privilegovaná role v rámci výmazu účtu; firma tyto záznamy nevidí. Firemní `action_invocations` zůstává firmě a nesmí obsahovat přihlašovací údaje účtu; ve firemní stopě po výmazu zůstane jen pseudonymní identifikátor podle pravidel výmazu. #96 umožňuje privilegované databázové roli mazat v mezích udělených práv; konkrétní postup výmazu a redakce implementuje #73.

- Odložené firemní kurzory konzumentů (`event_consumer_blocks`, #128) odkazují složeným klíčem na událost: řízený výmaz události nebo firmy v #73 musí nejdřív odstranit její odpovídající odložené kurzory.
