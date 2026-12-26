<?php

namespace App\Domain\Ai\Internal\Spending;

use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Útrata firmy za jeden den firmy a režim tahu (`company_spend_days`, návrh §1.6). Technický log
 * jako `model_calls` (ADR 0035): nepoužívá `BelongsToCompany`, čte se pod RLS hlavním spojením
 * v `CompanyContext::run()`. Zapisuje se jen {@see self::add()}.
 *
 * @property string $company_id
 * @property string $local_date
 * @property string $mode
 * @property int $cost_microusd
 * @property int $estimated_calls
 * @property int $unknown_usage_calls
 * @property string $recovered_call_ids
 */
final class CompanySpendDay extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'company_spend_days';

    protected $guarded = [];

    /**
     * Přičte útratu volání ke dni firmy z aktuální transakce spojení logu (`CompanyContext::run`).
     * Den firmy určí databáze z času `$occurredAt`, bez něj z času transakce, stejně jako
     * `model_calls.created_at`. Firmu, kterou nevidí, odmítne (prázdný den), útrata se tiše neztratí.
     * Shodu s {@see Timezone::localDate()} na přechodech času a u půlnoci firmy hlídá test (#758).
     *
     * Zapsaná placená útrata si po commitu sama zařadí hlídání stropů ({@see WatchCompanySpend}), mimo
     * transakci volajícího: žádná cesta zápisu (tah, řeč, dopsání z fronty) ho nemůže vynechat.
     *
     * @param  string|null  $recoveredCallId  opakovatelně doručované volání (fronta nebo hlas). Pro stejnou firmu, den a režim se podruhé nepřičte.
     */
    public static function add(CallSpend $spend, ?string $occurredAt = null, ?string $recoveredCallId = null): void
    {
        $companyId = CompanyContext::active(Connections::LOG);

        // `at time zone` bere uložený `companies.timezone`; že s ním databáze umí počítat,
        // hlídá při zápisu kontrola `companies_timezone_known` (#791).
        $log = DB::connection(Connections::LOG);
        $log->insert(<<<'SQL'
            insert into company_spend_days as spend
                (company_id, local_date, mode, cost_microusd, estimated_calls, unknown_usage_calls, recovered_call_ids)
            values (
                ?,
                (select (coalesce(?::timestamptz, now()) at time zone c.timezone)::date from companies c where c.id = ?),
                ?, ?, ?, ?, ?::uuid[]
            )
            on conflict (company_id, local_date, mode) do update set
                cost_microusd = spend.cost_microusd + excluded.cost_microusd,
                estimated_calls = spend.estimated_calls + excluded.estimated_calls,
                unknown_usage_calls = spend.unknown_usage_calls + excluded.unknown_usage_calls,
                recovered_call_ids = spend.recovered_call_ids || excluded.recovered_call_ids
            where not spend.recovered_call_ids && excluded.recovered_call_ids
            SQL, [
            $companyId,
            $occurredAt,
            $companyId,
            $spend->mode,
            $spend->costMicroUsd,
            (int) $spend->estimated,
            (int) $spend->unknownUsage,
            $recoveredCallId === null ? '{}' : '{'.$recoveredCallId.'}',
        ]);

        if ($spend->costMicroUsd > 0) {
            $log->afterCommit(fn () => WatchCompanySpend::schedule($companyId));
        }
    }
}
