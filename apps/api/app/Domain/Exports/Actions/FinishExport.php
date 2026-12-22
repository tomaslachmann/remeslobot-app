<?php

namespace App\Domain\Exports\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Exports\CompanyExport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Jak dopadlo složení exportu (#71): hotový archiv s koncem platnosti, nebo neúspěch (`$expiresAt` = null). Zapisuje
 * jen systém (úloha). Export, který se už nepřipravuje, nechá být; výsledek nese stav, který platí.
 */
final readonly class FinishExport implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $exportId, public ?CarbonImmutable $expiresAt, public int $missing = 0) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Výsledek exportu zapisuje jen systém.');
        }
        $export = LockedAggregate::find(CompanyExport::class, $this->exportId);
        if ($export->state !== CompanyExport::PREPARING) {
            return ['export_id' => $export->id, 'finished' => false, 'state' => $export->state];
        }
        $state = $this->expiresAt === null ? CompanyExport::FAILED : CompanyExport::READY;
        DB::table('company_exports')->where('id', $export->id)->update([
            'state' => $state,
            'missing' => $this->missing,
            'ready_at' => $this->expiresAt === null ? null : now(),
            'expires_at' => $this->expiresAt,
            'version' => DB::raw('version + 1'),
            'updated_at' => now(),
        ]);

        return ['export_id' => $export->id, 'finished' => true, 'state' => $state];
    }
}
