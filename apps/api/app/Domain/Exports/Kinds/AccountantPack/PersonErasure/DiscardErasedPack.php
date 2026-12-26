<?php

namespace App\Domain\Exports\Kinds\AccountantPack\PersonErasure;

use App\Domain\Exports\AnnounceExport;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Smaže archiv balíku, kterému výmaz člověka ukončil platnost ({@see PacksErasureStep}), až po potvrzení výmazu. Balík, který
 * se právě připravoval, řemeslníkovi oznámí jako nepřipravený: čeká na něj. Rozdělaný archiv po něm uklidí {@see BuildExport}.
 */
final class DiscardErasedPack implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $companyId, public string $exportId, public bool $wasPreparing) {}

    public function handle(ArchiveStore $store, AnnounceExport $announce): void
    {
        if ($this->wasPreparing) {
            $announce->failed(CompanyContext::run($this->companyId, fn () => CompanyExport::query()->findOrFail($this->exportId)));

            return;
        }
        $store->discard($this->companyId, $this->exportId);
    }
}
