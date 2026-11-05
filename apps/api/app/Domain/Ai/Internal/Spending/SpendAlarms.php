<?php

namespace App\Domain\Ai\Internal\Spending;

use App\Support\Logging\SafeLog;
use Throwable;

/**
 * Alarmy provozovateli k útratě. Nesou jen firmu, id a čísla, nikdy obsah volání ani zprávu
 * výjimky, která ho může obsahovat. Selhání logu nesmí shodit zápis útraty ani zaplacené volání
 * ({@see SafeLog}).
 *
 * TODO(#330): alarmy jsou zatím jen zápis do logu, doručení provozovateli přidá monitoring.
 */
final class SpendAlarms
{
    public static function unpricedCall(string $companyId, string $model, string $purpose): void
    {
        SafeLog::critical('Volání modelu mimo ceník: útrata je jen odhad.', [
            'company_id' => $companyId,
            'model' => $model,
            'purpose' => mb_substr($purpose, 0, 64),
        ]);
    }

    public static function recordFailed(RecoverCompanySpend $job, string $reason): void
    {
        SafeLog::critical('Útrata se nezapsala v transakci se záznamem volání, dopíše ji fronta.', [...self::context($job), 'reason' => $reason]);
    }

    public static function notQueued(RecoverCompanySpend $job, Throwable $e): void
    {
        SafeLog::critical('Útrata se nezapsala a nejde ani do fronty, doplň ji ručně podle tohoto alarmu.', [...self::context($job), 'failure' => $e::class]);
    }

    public static function recoveryFailed(RecoverCompanySpend $job, ?Throwable $e): void
    {
        // `queue:retry` bez uuid nic nespustí a `all` by pustilo všechny selhané joby.
        $uuid = $job->job?->uuid();

        SafeLog::critical(sprintf(
            'Útrata se nezapsala ani po opakování z fronty: job je ve failed_jobs, po opravě ho pusť znovu přes `php artisan queue:retry %s`.',
            $uuid ?? '<uuid z failed_jobs>',
        ), [...self::context($job), 'job_uuid' => $uuid, 'failure' => $e === null ? null : $e::class]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function context(RecoverCompanySpend $job): array
    {
        return [
            'company_id' => $job->companyId,
            'call_id' => $job->callId,
            'occurred_at' => $job->occurredAt,
            'mode' => $job->spend->mode,
            'cost_microusd' => $job->spend->costMicroUsd,
            'estimated' => $job->spend->estimated,
            'unknown_usage' => $job->spend->unknownUsage,
        ];
    }
}
