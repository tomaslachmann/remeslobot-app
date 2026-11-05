<?php

namespace App\Domain\PriceList;

use App\Domain\Actions\Rejection;
use App\Domain\Units\Unit;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Položka ceníku (CONTEXT: Položka ceníku), kořen agregátu; mění se jen akcemi modulu. Cena je
 * v haléřích (ADR 0039) a platí v jednotce položky, kód jednotky nepřevádí. Základ ceny je jméno
 * modulu z `PriceBases`, kód sazby je kód z `vat_rates`; firma, která DPH neúčtuje, ho nemá.
 *
 * @property string $id
 * @property string $company_id
 * @property string $name
 * @property Unit $unit
 * @property int $unit_price
 * @property string $currency
 * @property string $price_basis
 * @property string|null $vat_code
 * @property PriceListItemState $state
 * @property PriceListItemOrigin $origin
 * @property int $version
 */
final class PriceListItem extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'price_list_items';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'unit' => Unit::class,
            'unit_price' => 'integer',
            'state' => PriceListItemState::class,
            'origin' => PriceListItemOrigin::class,
            'version' => 'integer',
        ];
    }

    /**
     * Položky, ze kterých parťák smí počítat (CONTEXT: Ceník).
     *
     * @return Builder<self>
     */
    public static function confirmed(): Builder
    {
        return self::query()->where('state', PriceListItemState::Confirmed);
    }

    /**
     * Ceník má jen kladné ceny za jednotku (moje volba, CHECK `price_list_items_unit_price_check`).
     *
     * @throws Rejection
     */
    public static function assertPrice(int $unitPrice): void
    {
        if ($unitPrice <= 0) {
            throw new Rejection('invalid_price', 'Cena v ceníku musí být větší než nula.');
        }
    }
}
