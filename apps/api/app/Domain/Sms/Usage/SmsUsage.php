<?php

namespace App\Domain\Sms\Usage;

use Illuminate\Database\Eloquent\Model;

/**
 * Měření jedné odchozí SMS (`sms_usages`, #1035). Technický log jako `company_spend_days` (ADR 0035): nepoužívá
 * `BelongsToCompany`, čte se pod RLS v `CompanyContext::run()`; zapisuje ho jen {@see SmsUsages}.
 *
 * @property string $company_id
 * @property string $reference
 * @property string $local_date
 * @property int|null $parts
 * @property string|null $parts_source
 * @property int|null $price_micro
 * @property string|null $currency
 */
final class SmsUsage extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'sms_usages';

    protected $guarded = [];
}
