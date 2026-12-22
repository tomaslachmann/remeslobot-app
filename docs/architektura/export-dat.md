# Export dat firmy: záznamy jako JSON

Tvar souborů `*.json` v archivu „Odnes si všechno“ (#1621, story #72). Archiv, doklady a oznámení popisuje CONTEXT (Export) a ADR 0040. Každý soubor zapisuje jeden modul v `apps/api/app/Domain/Exports/Parts/<Část>`, společný zápis je `RecordsFile`.

## Pravidla tvaru

- Soubor je JSON pole v UTF-8, jeden záznam na řádku, od nejstaršího. Bez záznamů je to `[]`, soubor v archivu nechybí.
- Klíče jsou anglicky a v záznamu jsou vždy všechny; co firma neví, je `null`, prázdný seznam `[]`. Nový klíč smí přibýt, význam ani jméno stávajícího se nemění.
- `address` je trvalá adresa záznamu (`druh/uuid`), stejná jako v Šuplíku. Odkazy (`customer`, `job`, `person`, `replaces`…) jsou adresy záznamů v ostatních souborech.
- Peníze jsou celá čísla v nejmenší jednotce měny vedle (`CZK`: haléře), nikdy desetinná.
- Okamžik je ISO 8601 s posunem pásma firmy (`2027-03-01T10:00:00+01:00`), den `RRRR-MM-DD`.
- `member` je jméno člena firmy, nebo `null`, když ho účet nemá.
- Jen data firmy. Nejsou tu volání modelu, tahy, návrhy, přístupové údaje ani ID uživatelů.

## Soubory

| Soubor | Co obsahuje | Klíče |
|---|---|---|
| `people.json` | lidé; sloučený člověk není další záznam, jeho adresu nese výsledný | `address`, `previous_addresses[]`, `kind`, `name`, `short_name`, `initial`, `name_forms`, `roles[]`, `identifiers[]` (`type`, `value` v E.164 nebo e-mail, `verified`), `unverified_contacts[]` (`type`, `value`), `billing` (`name`, `address` po částech, `ico`, `dic`), `reply_mode`, `preferred_channel`, `contact_refused`, `created_at`, `erased_at` |
| `jobs.json` | zakázky v každém stavu, i založené omylem | `address`, `title`, `status`, `close_reason`, `close_note`, `customer`, `contacts[]` (`person`, `note`), `job_site_address`, `source_channel`, `enquiry_brief` a `company_brief` (`about`, `open`), `created_at` |
| `appointments.json` | termíny všech členů v každém stavu, i nabídnuté a zrušené | `address` (`visits/…`), `kind`, `state`, `end_reason`, `proposed_by`, `job`, `member`, `parts[]` (`starts_at`, `ends_at`), `replaces`, `created_at` |
| `calendar.json` | napřed obsazené časy, pak nepřítomnosti, i ukončené | společné `address`, `kind`, `member`; `busy_time`: `source`, `starts_at`, `ends_at`; `absence`: `state`, `first_day`, `return_date` (první den zpátky) |
| `price_list.json` | položky ceníku, i nepotvrzené a vyřazené | `address`, `name`, `unit`, `unit_price`, `currency`, `price_basis` (`net` bez DPH, `gross` s DPH, neplátce `null`), `vat_code`, `state`, `origin`, `created_at` |
| `agreements.json` | dohody s Bárou, každá verze; platí ta bez `valid_until` | `address`, `kind`, `sentence`, `params` (objekt podle druhu), `scope_type`, `scope` (adresa člověka nebo zakázky, jinak jméno role, skupiny nebo ID firmy), `applies_to`, `origin`, `valid_from`, `valid_until`, `replaces` |
| `memories.json` | co si Bára pamatuje; co už nedrží, je kostra bez textu | `address`, `kind`, `text`, `subject`, `person`, `job`, `member`, `origin`, `about_money`, `remembered_at`, `valid_until`, `forgotten_at`, `replaces` |
| `costs.json` | náklady, i zrušené (`cancelled_at`) | `address`, `description`, `supplier`, `purchased_on`, `total`, `vat_amount`, `currency`, `job`, `cost_only`, `origin`, `file_id`, `unclear_fields[]`, `receipt_lines[]` (`position`, `name`, `quantity` jako desetinný text, `unit`, `unit_price`, `total`, `unclear_fields[]`), `created_at`, `cancelled_at` |

## Co v souborech není

- **Vymazaný člověk (#296):** zůstává jen kostra v `people.json` (`erased_at`, druh, role, zákaz kontaktu), aby na ni odkazy ze zakázek vedly. Jeho údaje, texty jeho zakázek, paměť a dohody výmaz z databáze odstranil, takže v exportu nejsou.
- **Paměť o řemeslníkovi ve firmě s víc členy:** slyší ji jen on sám (rozhodnutí z 10. 11. 2026) a archiv si stáhne kterýkoli člen. Ve firmě s jediným aktivním členem v exportu je, a jen ta o něm: paměť o tom, kdo už aktivním členem není, archiv nenese, i když ji databáze drží. Rozhoduje stav při skládání: archiv složený, dokud byl člen sám, si do konce jeho platnosti (24 hodin) stáhne i kolega přidaný mezitím.
- **Starší znění paměti**, které nahradila oprava: jen kostra bez textu, stejně jako zapomenutá paměť. Text vyprázdní už dotaz (`HeldMemories::forExport()`).
- **Záznamy, které export zatím nemá:** nabídky, platby, zápisník, předávací protokoly a údaje samotné firmy. „Odnes si všechno“ tedy zatím nejsou všechna data firmy; jestli a kdy přibudou, rozhodne zakladatel.
- Zprávy a soubory (#1622).
