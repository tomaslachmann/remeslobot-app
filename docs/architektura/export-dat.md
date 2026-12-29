# Export dat firmy: záznamy jako JSON

Tvar souborů `*.json` v archivu „Odnes si všechno“ (#1621, ostatní části #1622, story #72). Archiv, doklady a oznámení popisuje CONTEXT (Export) a ADR 0040. Každý soubor zapisuje jeden modul v `apps/api/app/Domain/Exports/Parts/<Část>`, společný zápis je `RecordsFile`.

## Pravidla tvaru

- Soubor je JSON pole v UTF-8, jeden záznam na řádku, od nejstaršího. Bez záznamů je to `[]`, soubor v archivu nechybí.
- Klíče jsou anglicky a v záznamu jsou vždy všechny; co firma neví, je `null`, prázdný seznam `[]`. Nový klíč smí přibýt, význam ani jméno stávajícího se nemění.
- `address` je trvalá adresa záznamu (`druh/uuid`), stejná jako v Šuplíku. Odkazy (`customer`, `job`, `person`, `replaces`…) jsou adresy záznamů v ostatních souborech.
- Peníze jsou celá čísla v nejmenší jednotce měny vedle (`CZK`: haléře), nikdy desetinná.
- Okamžik je ISO 8601 s posunem pásma firmy (`2027-03-01T10:00:00+01:00`), den `RRRR-MM-DD`.
- `member` je jméno člena firmy, nebo `null`, když ho účet nemá.
- Jen data firmy. Nejsou tu volání modelu, tahy, návrhy, přístupové údaje ani ID uživatelů.

## Co do exportu patří

Rozhodnutí zakladatele 25. 12. 2026, platí i pro nové části:

- **Jen platné a odeslané:** export obsahuje to, co platí nebo někomu odešlo; rozpracované a zahozené věci ne.
- **Rozhovor s Bárou jen tomu, komu patří:** patří členovi, ne firmě, takže u firmy s více členy v exportu firmy není.

Pravidlo zatím neplní tři části, opravit zbývá v #1622: rozepsané předávací protokoly (`handover_protocols.json`), dokumenty ve stavu `draft` (`papers.json`) a koncepty nabídek (`quotes.json`).

## Soubory

| Soubor | Co obsahuje | Klíče |
|---|---|---|
| `company.json` | údaje firmy, vždy jediný záznam | `address`, `name`, `ico`, `dic`, `vat_payer`, `price_basis` (jako v ceníku), `legal_form`, `registry_entry` (věta o zápisu v rejstříku), `registered_address` (sídlo po částech), `economic_activities[]` (`code`, `name`), `trade`, `region`, `phone_region`, `timezone`, `bank_accounts[]` (`number`, `iban`, `default`; bez odebraných), `working_hours` (ISO den 1–7 → úseky `[od, do]`; nenastavená `null`), `survey_minutes` (délka zaměření), `members[]` (aktivní členové: `name`, `home_base` adresa výchozího místa, `working_hours` vlastní, jinak `null`) |
| `people.json` | lidé; sloučený člověk není další záznam, jeho adresu nese výsledný | `address`, `previous_addresses[]`, `kind`, `name`, `short_name`, `initial`, `name_forms`, `gender` (`female`, `male`, nebo `null`, když ho aplikace nezná), `roles[]`, `identifiers[]` (`type`, `value` v E.164 nebo e-mail, `verified`), `unverified_contacts[]` (`type`, `value`), `billing` (`name`, `address` po částech, `ico`, `dic`), `reply_mode`, `preferred_channel`, `contact_refused`, `created_at`, `erased_at` |
| `jobs.json` | zakázky v každém stavu, i založené omylem | `address`, `title`, `status`, `close_reason`, `close_note`, `customer`, `contacts[]` (`person`, `note`), `job_site_address`, `source_channel`, `enquiry_brief` a `company_brief` (`about`, `open`), `created_at` |
| `appointments.json` | termíny všech členů v každém stavu, i nabídnuté a zrušené | `address` (`visits/…`), `kind`, `state`, `end_reason`, `proposed_by`, `job`, `member`, `parts[]` (`starts_at`, `ends_at`), `replaces`, `created_at` |
| `calendar.json` | napřed obsazené časy, pak nepřítomnosti, i ukončené | společné `address`, `kind`, `member`; `busy_time`: `source`, `starts_at`, `ends_at`; `absence`: `state`, `first_day`, `return_date` (první den zpátky) |
| `price_list.json` | položky ceníku, i nepotvrzené a vyřazené | `address`, `name`, `unit`, `unit_price`, `currency`, `price_basis` (`net` bez DPH, `gross` s DPH, neplátce `null`), `vat_code`, `state`, `origin`, `created_at` |
| `agreements.json` | dohody s Bárou, každá verze; platí ta bez `valid_until` | `address`, `kind`, `sentence`, `params` (objekt podle druhu), `scope_type`, `scope` (adresa člověka nebo zakázky, jinak jméno role, skupiny nebo ID firmy), `applies_to`, `origin`, `valid_from`, `valid_until`, `replaces` |
| `memories.json` | co si Bára pamatuje; co už nedrží, je kostra bez textu | `address`, `kind`, `text`, `subject`, `person`, `job`, `member`, `origin`, `about_money`, `remembered_at`, `valid_until`, `forgotten_at`, `replaces` |
| `notebook.json` | Zápisník včetně hotových a zrušených položek. `people` odkazuje na lidi, kterých se položka týká. | `address`, `list`, `text`, `quantity` jako desetinný text, `unit`, `state` (`open`, `done`, `cancelled`), `origin` (`conversation` z rozhovoru, `quote` z nabídky), `job`, `people[]`, `remind_at`, `recurrence` (`unit` je četnost `daily`, `weekly`, `monthly`, `yearly`; `every` krok; `day` den v měsíci, nebo `null`; `time` místní čas firmy `HH:MM`), `created_at` |
| `costs.json` | náklady, i zrušené (`cancelled_at`) | `address`, `description`, `supplier`, `purchased_on`, `total`, `vat_amount`, `currency`, `job`, `cost_only`, `origin`, `file_id`, `unclear_fields[]`, `receipt_lines[]` (`position`, `name`, `quantity` jako desetinný text, `unit`, `unit_price`, `total`, `unclear_fields[]`), `created_at`, `cancelled_at` |
| `quotes.json` | nabídky v každém stavu, i koncept; každá se všemi verzemi (neodeslaná má `sent_at` `null`) | `address`, `job`, `state`, `accepted_revision_no`, `accepted_at`, `decline_reason` (slova zákazníka), `revisions[]`: `revision_no`, `sent_at`, `price_basis`, `payment_method`, `taxable_date`, `valid_until`, `currency`, `base`, `vat`, `total`, `cash_rounding`, `payable`, `lines[]` (`position`, `name`, `quantity` jako desetinný text, `unit`, `unit_price`, `vat_mode`, `vat_code`, `vat_rate_bp` v setinách procenta, `vat_estimated`, `origin`, `price_list_item`); `created_at` |
| `payments.json` | platby, i stornované (`reversed_at`) | `address`, `source` (`manual`, `bank`), `amount`, `currency`, `paid_on`, `documents[]` (`document` jako adresa `invoices/…`, `number` = tištěné číslo, pod kterým je doklad ve složce `documents/`, `amount`), `member` (kdo platbu zapsal), `told_at`, `reversed_at`, `reversed_by_member`, `created_at` |
| `rooms.json` | místnosti: jeden rozhovor firmy s jedním člověkem; `person` je `null` u skrytého čísla | `address` (`rooms/…`), `person`, `created_at` |
| `messages.json` | zprávy v místnostech, i nedoručené a stažené před odesláním (`status`) | `address` (`inbound_messages/…` příchozí, `outbound_messages/…` odchozí), `room`, `job`, `direction`, `channel`, `written_by` (`customer`, `assistant`, `tradesman`), `person` (kdo psal, i kontaktní osoba), `member` (člen, který zprávu napsal sám), `subject` (předmět e-mailu: u odchozí zprávy ten, se kterým odešla, u příchozí ten, který napsal zákazník), `body`, `file_ids[]`, `reply_to`, `status` (příchozí `null`), `delivered_at`, `read_at`, `created_at` |
| `conversation.json` | rozhovor řemeslníka s Bárou v aplikaci v pořadí, jak šel; jen ve firmě s jediným aktivním členem | `address`, `written_by` (`tradesman`, `assistant`), `text`, `block` (co Bára ukázala: `type` a `slots` podle druhu, jinak `null`), `file_id` (soubor, který řemeslník poslal), `created_at` |
| `handover_protocols.json` | předávací protokoly, i rozepsané (`signed_at` `null`) | `address`, `job`, `work`, `reservations`, `photo_file_ids[]`, `signed_at`, `created_at` |
| `papers.json` | dokumenty kromě zahozených, každý se všemi verzemi | `address`, `job`, `person` (u dokumentu bez zakázky), `state` (`draft`, `partly_signed`, `signed`), `signed_at`, `versions[]` (`number`, `title`, `blocks[]` (`id`, `type`, `slots`), `signers[]`, `created_at`), `created_at` |
| `files.json` | každý soubor, který do firmy nahrál člověk (fotky, účtenky, přílohy), i ten, který v archivu není | `file_id` (vede na něj `file_id` nákladu a `file_ids` zprávy), `path` (cesta v archivu; `null`, když v něm není), `not_exported` (proč: `pending` ještě neprošel kontrolou virů, `infected` zavirovaný, `unverifiable` nešel ověřit, `unreadable` obsah chybí nebo je poškozený; jinak `null`), `type` (MIME), `size` v bajtech, `job`, `created_at` |

## Soubory mimo JSON

- `documents/`: PDF a ISDOC vystavených dokladů podle tištěného čísla.
- `quotes/<ID nabídky>-<číslo verze>.pdf`: PDF odeslaných verzí nabídek, ID a číslo jako v `quotes.json`.
- `handover_protocols/<ID protokolu>.pdf`: PDF podepsaných předávacích protokolů i s fotkami a podpisem.
- `papers/<ID dokumentu>-<číslo verze>.<formát>`: uložené soubory verzí dokumentů, PDF a Word, o který si řemeslník řekl. PDF nahrazené verze firma mít nemusí; když chybí PDF poslední verze, je v `missing.txt`.
- `files/<zakázka>/<den nahrání>-<ID souboru>.<přípona>`: nahrané soubory. Složka zakázky je její název (NFC, bez znaků, které ve jménu složky být nesmí, nejvýš 60 znaků) a posledních 8 znaků jejího ID; soubor bez zakázky je v `files/no-job/`. Účtenka patří do zakázky svého nákladu. Jméno souboru od odesílatele se neuchovává. Fotka, kterou systém po nahrání převedl na JPEG, je v archivu jako JPEG, původní obsah už firma nemá.
- Co se nedostalo do archivu, vyjmenuje i `missing.txt` slovy.

## Co v souborech není

- **Vymazaný člověk (#296):** zůstává jen kostra v `people.json` (`erased_at`, druh, role, zákaz kontaktu), aby na ni odkazy ze zakázek vedly. Jeho údaje, texty jeho zakázek, paměť a dohody výmaz z databáze odstranil, takže v exportu nejsou. Důvod odmítnutí nabídky (`decline_reason`) výmaz z databáze zatím nemaže (#1569), proto ho u nabídek zakázek vymazaného zákazníka nevydá sama část nabídek. Položky nabídky a platby zůstávají. Název položky je volný text a může nést jméno; výmaz ho zatím nemění (#1569), takže v exportu je tak, jak ho drží databáze. Zprávy z jeho místnosti výmaz smazal a v místnosti někoho jiného po nich a po odpovědích na ně zůstal řádek bez textu (#1569); část zpráv tyhle řádky i jeho prázdnou místnost vynechá, a s nimi i zprávy k jeho zakázkám, které výmaz nemění. Zpráva ze skrytého čísla v exportu zůstane, ke člověku ji nic neváže. Záznamy Zápisníku u jeho zakázek a ty, u kterých je uložené, že jsou o něm, výmaz smazal; záznam bez zakázky i vazby na člověka zůstává a jeho jméno v něm může být dál. Archiv hotový nebo skládaný před výmazem jeho texty nese až do konce platnosti (24 hodin); zahodit ho má výmaz (#1569).
- **Koncepty faktur a dobropisů:** v exportu jsou jen vystavené doklady.
- **Schválená znění zpráv firmy** (`template_wordings`).
- **Vrácená zpráva:** co řemeslník vrátil dřív, než to odešlo, v exportu není, stejně jako v historii rozhovoru v aplikaci.
- **Odkaz do portálu ve zprávě:** `body` odchozí zprávy nese zástupné místo, ne adresu; ta by otevřela portál zákazníka. Příchozí e-mail je celý tak, jak přišel: když zákazník v odpovědi cituje zprávu s odkazem, je adresa v citaci.
- **Paměť o řemeslníkovi ve firmě s víc členy:** slyší ji jen on sám (rozhodnutí z 10. 11. 2026) a archiv si stáhne kterýkoli člen. Ve firmě s jediným aktivním členem v exportu je, a jen ta o něm: paměť o tom, kdo už aktivním členem není, archiv nenese, i když ji databáze drží. Rozhoduje stav při skládání: archiv složený, dokud byl člen sám, si do konce jeho platnosti (24 hodin) stáhne i kolega přidaný mezitím.
- **Starší znění paměti**, které nahradila oprava: jen kostra bez textu, stejně jako zapomenutá paměť. Text vyprázdní už dotaz (`HeldMemories::forExport()`).
- **Soubory vymazaného člověka:** nahrané k jeho zakázce, k němu, v jeho zprávách a v odpovědích na ně, ani PDF jeho nabídek. Výmaz je z databáze a úložiště zatím nemaže (#1569), proto je vynechá sama část, i z `files.json`. Účtenka nákladu zůstává jako podklad pro účetní, i když je u jeho zakázky nebo přišla v jeho zprávě.
- **Předávací protokoly a dokumenty vymazaného člověka:** podepsané v exportu zůstávají beze změny jako vystavené doklady (ADR 0040), nepodepsané výmaz z databáze smazal.
- **Rozhovor s Bárou ve firmě s víc členy:** každý člen vidí jen svůj a archiv si stáhne kterýkoli, takže `conversation.json` je prázdný; stejné pravidlo jako u paměti o řemeslníkovi. Tahy, ve kterých Bára pracovala s vymazaným člověkem, smazal výmaz a v souboru nejsou.
- **Karty, kroky a přemýšlení Báry:** v `conversation.json` jen to, co kdo napsal nebo co Bára ukázala. Co z karty vzniklo, je v ostatních souborech.

## Platnost

Archiv jde stáhnout 24 hodin. Nový hotový export všech dat dřívějšímu platnost hned ukončí a jeho archiv smaže; dokud se nový skládá nebo když se nepodaří, starší platí dál. Balíků pro účetní se to netýká.
