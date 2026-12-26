<?php

namespace App\Domain\Proposals\Commands\AccountDeletion;

use App\Domain\Actions\Rejection;
use App\Domain\Exports\CompanyExport;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Karta „Smazat účet?“, která čeká na export dat (#323): založí se, až jdou data stáhnout. Export, který se nepodařil,
 * kartu nezaloží; řemeslník o něm dostane stávající oznámení a o smazání si řekne znovu. Klíč karty je z exportu
 * a uživatele: víc čekání na tentýž export dá každému jednu kartu.
 */
final class RaiseCardAfterExport implements ShouldQueue
{
    use Queueable;

    /** Za kolik sekund se na export podívá znovu. */
    public const int LOOK_AGAIN_SECONDS = 30;

    /** Čekání není chyba: konec určí {@see self::retryUntil()} a stav exportu, ne počet pokusů. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public function __construct(public string $companyId, public string $userId, public string $exportId) {}

    public function retryUntil(): CarbonImmutable
    {
        return CarbonImmutable::now()->addHours(CompanyExport::QUEUED_AT_MOST_HOURS + CompanyExport::STUCK_AFTER_HOURS + 1);
    }

    /** @throws Rejection kartu založit nešlo */
    public function handle(AccountDeletionCards $cards): void
    {
        $export = CompanyContext::run($this->companyId, fn (): ?CompanyExport => CompanyExport::query()->find($this->exportId));
        if ($export?->running() === true) {
            $this->release(self::LOOK_AGAIN_SECONDS);

            return;
        }
        // Mezitím mohl účet smazat kartou z jiné firmy.
        if ($export?->downloadable() === true && AccountDeletion::of($this->userId) === null) {
            $cards->raise($this->companyId, $this->userId, "account-deletion:export:{$this->exportId}:{$this->userId}");
        }
    }
}
