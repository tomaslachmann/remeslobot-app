<?php

namespace App\Domain\Ai\Internal\Spending;

use App\Domain\Ai\Internal\Recording\ModelCall;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * Dopíše útratu volání nebo řeči (#2446), jejíž zápis selhal (návrh §1.6, ADR 0035): útrata se
 * tiše neztratí. Job jde do fronty spojením logu ({@see self::QUEUE_CONNECTION}), aby ho
 * nesmazal rollback volajícího. Nese jen čísla a id, žádný obsah volání.
 *
 * Fronta job doručuje aspoň jednou, přičíst se má právě jednou: znovu doručený job nepřičte
 * díky `recovered_call_ids`. Když se transakce ve skutečnosti commitla a jen se to nedozvěděl
 * klient, záznam volání existuje a útrata už je v agregátu.
 */
final class RecoverCompanySpend implements ShouldQueue
{
    use Queueable;

    /** Spojení fronty ze `config/queue.php`: tatáž tabulka a workery, jiná transakce. */
    public const string QUEUE_CONNECTION = 'database_log';

    /**
     * Odklad prvního pokusu v sekundách: commit přerušeného spojení může na serveru ještě běžet
     * a job, který ho předběhne, by záznam volání neviděl a útratu přičetl podruhé.
     */
    private const int FIRST_ATTEMPT_DELAY = 10;

    public int $tries = 6;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900, 3600];

    public function __construct(
        public string $companyId,
        public string $callId,
        public string $occurredAt,
        public CallSpend $spend,
    ) {
        $this->onConnection(self::QUEUE_CONNECTION);
    }

    /**
     * Zařadí dopsání útraty a pak spustí alarm: selhání alarmu tak o útratu nepřipraví. Čas volání
     * určí volající, databáze teď možná neodpovídá. Když nejde ani zařadit, zůstanou čísla v alarmu.
     *
     * @param  string  $reason  důvod selhání bez obsahu volání
     * @return bool `false` = job se nezařadil a útrata zatím není nikde než v alarmu
     */
    public static function schedule(string $companyId, string $callId, string $occurredAt, CallSpend $spend, string $reason): bool
    {
        $job = new self($companyId, $callId, $occurredAt, $spend);
        $job->delay(self::FIRST_ATTEMPT_DELAY);

        try {
            Bus::dispatch($job);
        } catch (Throwable $e) {
            SpendAlarms::notQueued($job, $e);

            return false;
        }

        SpendAlarms::recordFailed($job, $reason);

        return true;
    }

    public function handle(): void
    {
        CompanyContext::run($this->companyId, function (): void {
            // TODO(#330): vědomé omezení: transakce se commitla, klient to viděl jako selhání a záznam
            // volání zmizí dřív, než job doběhne (výmaz člověka, `queue:retry` po konci retence). Job pak
            // záznam nenajde a útratu přičte podruhé.
            if (! ModelCall::on(Connections::LOG)->whereKey($this->callId)->exists()) {
                CompanySpendDay::add($this->spend, $this->occurredAt, $this->callId);
            }
        }, Connections::LOG);
    }

    public function failed(?Throwable $e): void
    {
        SpendAlarms::recoveryFailed($this, $e);
    }
}
