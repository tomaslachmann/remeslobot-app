<?php

namespace App\Domain\Subscriptions;

use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Předplatné firmy (CONTEXT: Předplatné): tarif, cenový bod, období platby a minuty období.
 * Firma má právě jedno; stav firmy (zkušební období, aktivní, úsporný režim) nese `companies.mode`.
 * Částky jsou v haléřích bez DPH; cenu s DPH pro zobrazení spočítá až `DocumentTotals` (#46).
 * Minuty období počítají převzaté hovory (#321), ručně se nezapisují.
 *
 * @property string $id
 * @property string $plan
 * @property int $price_point cena tarifu za měsíc v haléřích bez DPH
 * @property string $currency
 * @property string $billing_period
 * @property int $minutes_included
 * @property int $minutes_used_period
 * @property int $overage_cap strop doplatku za období v haléřích
 * @property CarbonImmutable $period_start
 * @property CarbonImmutable $trial_ends_at
 * @property int $version
 */
final class Subscription extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    /** Okamžiky s posunem: začátek období je v pásmu firmy a `timestamptz` ho tak uloží správně. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return [
            'price_point' => 'integer',
            'minutes_included' => 'integer',
            'minutes_used_period' => 'integer',
            'overage_cap' => 'integer',
            'period_start' => 'immutable_datetime',
            'trial_ends_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
