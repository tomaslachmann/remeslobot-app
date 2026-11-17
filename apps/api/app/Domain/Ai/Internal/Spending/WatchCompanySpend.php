<?php

namespace App\Domain\Ai\Internal\Spending;

use App\Domain\Ai\Spending\SpendWatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * Po zápisu útraty firmy pustí {@see SpendWatch} ve frontě (#1120): hranice stropů se hlídají mimo
 * tah a mimo transakci zápisu tahu. Job jde spojením logu jako {@see RecoverCompanySpend}, aby ho
 * nesmazal rollback volajícího. Nese jen ID firmy.
 *
 * Unikátní zámek job nemá: zámek v databázové cache by se bral v transakci tahu. Každé placené
 * volání zařadí vlastní job; hlídání je idempotentní.
 */
final class WatchCompanySpend implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(public string $companyId)
    {
        $this->onConnection(RecoverCompanySpend::QUEUE_CONNECTION);
    }

    /** Zařadí hlídání; nikdy nevyhodí, selhání jen nahlásí: tah zákazníka na tom nezávisí. */
    public static function schedule(string $companyId): void
    {
        try {
            Bus::dispatch(new self($companyId));
        } catch (Throwable $e) {
            SpendAlarms::watchNotQueued($companyId, $e);
        }
    }

    public function handle(SpendWatch $watch): void
    {
        $watch->recorded($this->companyId);
    }

    public function failed(?Throwable $e): void
    {
        SpendAlarms::watchFailed($this->companyId, $e);
    }
}
