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

    public static function costOf(Company $company): int
    {
        return (int) self::table()->where('company_id', $company->id)->sum('cost_microusd');
    }

    /** Útrata firmy za den a režim přímo do agregátu (bez volání modelu). */
    public static function spent(Company $company, string $day, int $microUsd, string $mode = 'customer'): void
    {
        self::table()->insert([
            'company_id' => $company->id, 'local_date' => $day, 'mode' => $mode,
            'cost_microusd' => $microUsd, 'estimated_calls' => 0, 'unknown_usage_calls' => 0,
        ]);
    }

    /** Denní kurz ČNB platný od `$day`: `$millicrowns` tisícin koruny za 1 USD. */
    public static function rate(string $day, int $millicrowns): void
    {
        DB::connection(Connections::OWNER)->table('usd_exchange_rates')->insert(['valid_on' => $day, 'amount' => 1, 'rate_millicrowns' => $millicrowns]);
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

    public static function job(Company $company, string $callId, ?string $occurredAt = null, int $cost = 1000): RecoverCompanySpend
    {
        return new RecoverCompanySpend($company->id, $callId, $occurredAt ?? now()->toIso8601String(), new CallSpend($cost, estimated: false, unknownUsage: false, unpricedModel: false));
    }
}
