<?php

namespace Tests\Support\Documents;

use App\Domain\Company\Company;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CompanyActions;

/** Koncepty faktur s řádkem, jak ho zapíše faktura z věty: řečená cena položky ceníku (#1224). */
final class SaidLines
{
    /** Řádek konceptu `$document` s cenou `$price` haléřů za jednotku; položka a původ podle zadání. */
    public static function add(Company $company, string $document, ?string $item, int $price = 38000, string $origin = 'said', string $unit = 'square_metre'): void
    {
        $result = CompanyActions::run($company, new RunStatement(
            "insert into document_lines (id, company_id, document_id, position, name, quantity, unit, unit_price, currency, vat_mode, vat_rate_bp, origin, price_list_item_id)
             values (gen_random_uuid(), ?, ?, (select coalesce(max(position), 0) + 1 from document_lines where document_id = ?), 'Pokládka vinylu', 20, ?, ?, 'CZK', 'non_payer', 0, ?, ?)",
            [$company->id, $document, $document, $unit, $price, $origin, $item],
        ));
        expect($result->ok())->toBeTrue();
    }

    /** Koncept faktury u zakázky `$job` (nová, když chybí) s jedním řádkem; vrátí ID dokladu. */
    public static function draft(Company $company, ?string $item, ?string $job = null, int $price = 38000, string $origin = 'said', string $unit = 'square_metre'): string
    {
        $document = DocumentDrafts::create($company, job: $job);
        self::add($company, $document, $item, $price, $origin, $unit);

        return $document;
    }
}
