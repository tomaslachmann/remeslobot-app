<?php

namespace App\Domain\Quotes;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Snapshot nabídky; odeslaný obsah a položky zamyká i databáze (ADR 0006).
 *
 * @property string $id
 * @property string $company_id
 * @property string $quote_id
 * @property int $revision_no
 * @property string $price_basis
 * @property string $currency
 * @property string $taxable_date
 * @property string|null $valid_until
 * @property string $payment_method
 * @property array<string, mixed> $totals
 * @property Carbon|null $sent_at
 */
final class QuoteRevision extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['revision_no' => 'integer', 'totals' => 'array', 'sent_at' => 'immutable_datetime'];
    }

    /** @return list<array<string, mixed>> */
    public function lines(): array
    {
        $lines = [];
        foreach (DB::table('quote_lines')->where('revision_id', $this->id)->orderBy('position')->get() as $row) {
            /** @var array<string, mixed> $attributes Sloupce vrácené databází mají textové názvy. */
            $attributes = get_object_vars($row);
            $lines[] = $attributes;
        }

        return $lines;
    }
}
