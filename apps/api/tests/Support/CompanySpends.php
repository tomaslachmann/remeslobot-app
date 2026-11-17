<?php

namespace Tests\Support;

use App\Domain\Ai\Internal\Spending\CallSpend;
use App\Domain\Ai\Internal\Spending\RecoverCompanySpend;
use App\Domain\Company\Company;
use App\Support\Tenancy\Connections;
use ArrayObject;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Čtení agregátu útraty a práce s frontou jeho dopsání pro testy. Čte a nastavuje vlastník, ať test
 * nezávisí na RLS; izolaci firem ověřuje vlastní test.
 */
final class CompanySpends
{
    /** Kurz 20 Kč/USD: 1 Kč = 50 000 mikro-USD. */
    private const int MICRO_USD_PER_CROWN_AT_20 = 50_000;

    public static function table(): Builder
    {
        return DB::connection(Connections::OWNER)->table('company_spend_days');
    }

    /**
     * @return Collection<int, stdClass>
     */
    public static function of(Company $company): Collection
    {
        return self::table()->where('company_id', $company->id)->orderBy('local_date')->orderBy('mode')->get();
    }

    /**
     * Firma dnes (den firmy) utratila za model `$crowns` Kč při kurzu 20 Kč/USD platném od minulého
     * měsíce: skutečný agregát a kurz ČNB, nad kterými počítá port stropu útraty (návrh §1.6).
     */
    public static function spentToday(Company $company, int $crowns): void
    {
        $today = $company->today();
        DB::connection(Connections::OWNER)->table('usd_exchange_rates')
            ->insertOrIgnore(['valid_on' => (string) $today->firstOfMonth()->previous(), 'amount' => 1, 'rate_millicrowns' => 20_000]);
        self::table()->insert([
            'company_id' => $company->id, 'local_date' => (string) $today, 'mode' => 'tradesman',
            'cost_microusd' => $crowns * self::MICRO_USD_PER_CROWN_AT_20, 'estimated_calls' => 0, 'unknown_usage_calls' => 0,
        ]);
    }

    public static function costOf(Company $company): int
    {
        return (int) self::table()->where('company_id', $company->id)->sum('cost_microusd');
    }

    public static function queue(): Builder
    {
        return DB::connection(Connections::OWNER)->table('queue_jobs');
    }

    /** Spustí worker spojení `database` na jeden job, jako by jeho backoff už uplynul. */
    public static function work(): void
    {
        self::queue()->update(['available_at' => now()->getTimestamp()]);
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'default']);
    }

    /**
     * Alarmy provozovateli v pořadí, jak přišly: [zpráva, kontext].
     *
     * @return ArrayObject<int, array{0: string, 1: array<string, mixed>}>
     */
    public static function captureAlarms(): ArrayObject
    {
        $alarms = new ArrayObject;
        Log::spy();
        Log::shouldReceive('critical')->andReturnUsing(function (string $message, array $context) use ($alarms): void {
            $alarms[] = [$message, $context];
        });

        return $alarms;
    }

    /** Job dopsání útraty; režim je účel volání z {@see ModelCallRecords}, ať job trefí týž řádek jako běžné volání. */
    public static function job(Company $company, string $callId, ?string $occurredAt = null, int $cost = 1000): RecoverCompanySpend
    {
        return new RecoverCompanySpend($company->id, $callId, $occurredAt ?? now()->toIso8601String(), new CallSpend($cost, estimated: false, unknownUsage: false, unpricedModel: false, mode: 'test'));
    }
}
