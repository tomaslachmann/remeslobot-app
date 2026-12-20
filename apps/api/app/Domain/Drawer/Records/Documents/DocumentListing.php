<?php

namespace App\Domain\Drawer\Records\Documents;

use App\Domain\Drawer\Records\Invoices\InvoiceBilling;
use App\Domain\Quotes\Quote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Doklad v pohledu „Vše“ (#2066): řádek ze sjednocení vystavených faktur ({@see InvoiceBilling::issued()}) a nabídek,
 * jen ID a čas, podle kterého se řadí (vystavení faktury, vznik nabídky; stejný čas má řádek druhu `invoices`
 * a `quotes`). Co řádek ukazuje, načte {@see DocumentsRecordKind} z dokladů samotných.
 * Firmu drží globální rozsahy obou modelů.
 *
 * @property string $id
 * @property string|null $listed_at
 */
final class DocumentListing extends Model
{
    private const string TABLE = 'document_listing';

    protected $table = self::TABLE;

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /** @return Builder<self> */
    public static function documents(): Builder
    {
        $invoices = InvoiceBilling::issued();
        $quotes = Quote::query();
        $union = $invoices->select([$invoices->qualifyColumn('id'), $invoices->qualifyColumn('issued_at').' as listed_at'])
            ->unionAll($quotes->select([$quotes->qualifyColumn('id'), $quotes->qualifyColumn('created_at').' as listed_at']));

        return self::query()->fromSub($union, self::TABLE);
    }
}
