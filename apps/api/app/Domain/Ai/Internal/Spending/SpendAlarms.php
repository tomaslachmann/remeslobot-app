<?php

namespace App\Domain\Ai\Internal\Spending;

use App\Support\Logging\SafeLog;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\Cache;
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
    /** Jak dlouho se alarm „chybí kurz“ pro týž den nezopakuje (převod běží v každé kontrole stropu). */
    private const int MISSING_RATE_ALARM_SECONDS = 3600;

    /** Alarm tvrdého stropu nejvýš jednou za firmu a měsíc: drží déle než nejdelší měsíc. */
    private const int HARD_CAP_ALARM_SECONDS = 32 * 24 * 3600;

    /**
     * Útrata firmy za měsíc dosáhla tvrdého stropu (#1120). Alarm říká, v jakém úsporném režimu firma
     * po přepnutí je: firma v úsporném režimu z jiného důvodu (konec zkušebního období) v něm zůstane.
     * Pro firmu a měsíc nejvýš jednou; když nejde ani cache, alarm odejde vždy.
     *
     * @param  string  $month  první den měsíce firmy (`Y-m-d`)
     * @param  string|null  $modeReason  důvod úsporného režimu firmy po přepnutí (`null` = není v něm)
     */
    public static function hardCapReached(string $companyId, string $month, int $hellers, ?string $modeReason): void
    {
        if (! self::once("spend-hard-cap-alarm:{$companyId}:{$month}", self::HARD_CAP_ALARM_SECONDS)) {
            return;
        }
        SafeLog::critical(sprintf('Firma dosáhla tvrdého stropu útraty za model; úsporný režim: %s.', $modeReason ?? 'žádný'), [
            'company_id' => $companyId,
            'month' => $month,
            'hellers' => $hellers,
            'mode_reason' => $modeReason,
        ]);
    }

    /** Hlídání stropů po zápisu útraty se nezařadilo; stropy se zkontrolují po dalším zápisu útraty (#1120). */
    public static function watchNotQueued(string $companyId, Throwable $e): void
    {
        SafeLog::critical('Hlídání stropů útraty se nezařadilo do fronty, zkontrolují se po dalším zápisu útraty firmy.', [
            'company_id' => $companyId,
            'failure' => $e::class,
        ]);
    }

    /** Hlídání stropů selhalo i po opakování: firma možná nedostala oznámení nebo nepřešla do úsporného režimu (#1120). */
    public static function watchFailed(string $companyId, ?Throwable $e): void
    {
        SafeLog::critical('Hlídání stropů útraty selhalo i po opakování: oznámení firmě nebo úsporný režim možná chybí, zkontrolují se po dalším zápisu útraty firmy.', [
            'company_id' => $companyId,
            'failure' => $e === null ? null : $e::class,
        ]);
    }

    public static function unpricedCall(string $companyId, string $model, string $purpose): void
    {
        SafeLog::critical('Volání modelu mimo ceník: útrata je jen odhad.', [
            'company_id' => $companyId,
            'model' => $model,
            'purpose' => mb_substr($purpose, 0, 64),
        ]);
    }

    /**
     * Útratu nejde převést na koruny: žádný kurz ČNB do toho dne (#1117). Stropy útraty bez něj
     * nefungují. Pro týž den nejvýš jednou za hodinu; když nejde ani cache, alarm odejde vždy.
     */
    public static function exchangeRateMissing(LocalDate $day): void
    {
        if (! self::once('usd-rate-missing-alarm:'.$day, self::MISSING_RATE_ALARM_SECONDS)) {
            return;
        }
        SafeLog::critical(sprintf('Chybí kurz USD z ČNB: útratu nejde převést na koruny, stáhni kurz přes `php artisan ai:fetch-usd-rate --day=%s`.', $day), [
            'day' => (string) $day,
        ]);
    }

    /** Denní kurz se nestáhl nebo neuložil; převod útraty do té doby bere poslední známý (#1117). */
    public static function exchangeRateNotFetched(LocalDate $day, Throwable $e): void
    {
        SafeLog::critical(sprintf('Kurz USD z ČNB se nestáhl nebo neuložil, převod útraty bere poslední známý kurz. Po opravě: `php artisan ai:fetch-usd-rate --day=%s`.', $day), [
            'day' => (string) $day,
            'failure' => $e::class,
        ]);
    }

    /** V pracovní den ČNB vrátila starší lístek: dnešní kurz zatím chybí, platí poslední známý (#1117). */
    public static function exchangeRateStale(LocalDate $day, LocalDate $published): void
    {
        SafeLog::warning('Lístek ČNB pro dnešní pracovní den zatím není, převod útraty bere poslední známý kurz.', [
            'day' => (string) $day,
            'published' => (string) $published,
        ]);
    }

    public static function recordFailed(RecoverCompanySpend $job, string $reason): void
    {
        SafeLog::critical('Útrata se nezapsala, dopíše ji fronta.', [...self::context($job), 'reason' => $reason]);
    }

    /** Výkaz řeči po tomhle alarmu služba voice ještě opakuje se stejným `call_id` (#2446). */
    public static function notQueued(RecoverCompanySpend $job, Throwable $e): void
    {
        SafeLog::critical('Útrata se nezapsala a nejde ani do fronty. Doplň ji ručně podle tohoto alarmu, pokud její call_id mezitím není v company_spend_days.recovered_call_ids.', [...self::context($job), 'failure' => $e::class]);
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

    /** Je alarm s klíčem `$key` v posledních `$seconds` sekundách první? Bez cache raději víc alarmů než žádný. */
    private static function once(string $key, int $seconds): bool
    {
        try {
            return Cache::add($key, true, $seconds);
        } catch (Throwable) {
            return true;
        }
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
