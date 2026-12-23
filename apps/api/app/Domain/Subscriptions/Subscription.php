<?php

namespace App\Domain\Subscriptions;

use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Předplatné firmy (CONTEXT: Předplatné): tarif, cenový bod, období platby, předplacené období a minuty měsíce.
 * Firma má právě jedno; stav firmy (zkušební období, aktivní, úsporný režim) nese `companies.mode`.
 * Částky jsou v haléřích bez DPH; cenu s DPH pro zobrazení spočítá až `DocumentTotals` (#46).
 * Minuty a strop doplatku jsou měsíční (`cena-pilotu.md` §5.1): měsíc minut začíná
 * v `minutes_month_start` a je nezávislý na období platby, takže i při roční platbě se minuty
 * nulují každý měsíc. Minuty měsíce počítají převzaté hovory (#321), ručně se nezapisují.
 *
 * @property string $id
 * @property string $plan
 * @property int|null $price_point vylosovaná cena pilotu za měsíc v haléřích bez DPH
 * @property string $currency
 * @property string $billing_period
 * @property int $minutes_included minuty v ceně za měsíc minut
 * @property int $minutes_used_month minuty převzatých hovorů v aktuálním měsíci minut
 * @property int $overage_cap měsíční strop doplatku v haléřích
 * @property CarbonImmutable $minutes_month_start začátek aktuálního měsíce minut
 * @property CarbonImmutable|null $trial_ends_at
 * @property CarbonImmutable|null $paid_period_start začátek souvisle předplaceného období (platba předem ho nemění); `null`, dokud firma nezaplatila
 * @property CarbonImmutable|null $paid_period_end konec předplaceného období (vylučující)
 * @property CarbonImmutable|null $last_paid_at okamžik poslední přijaté platby
 * @property CarbonImmutable|null $payment_failed_at kdy platba neprošla; `null`, když žádná nečeká na zaplacení (#320)
 * @property CarbonImmutable|null $unpaid_since od kdy kvůli ní není zaplaceno ({@see Arrears\Arrears::unpaidSince()})
 * @property CarbonImmutable|null $arrears_notified_at první upozornění, od kterého běží lhůty ({@see Arrears\Arrears})
 * @property int $version
 */
final class Subscription extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    /** Okamžiky s posunem: začátek měsíce minut je v pásmu firmy a `timestamptz` ho tak uloží správně. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return [
            'price_point' => 'integer',
            'minutes_included' => 'integer',
            'minutes_used_month' => 'integer',
            'overage_cap' => 'integer',
            'minutes_month_start' => 'immutable_datetime',
            'trial_ends_at' => 'immutable_datetime',
            'paid_period_start' => 'immutable_datetime',
            'paid_period_end' => 'immutable_datetime',
            'last_paid_at' => 'immutable_datetime',
            'payment_failed_at' => 'immutable_datetime',
            'unpaid_since' => 'immutable_datetime',
            'arrears_notified_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
