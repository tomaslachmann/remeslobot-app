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
use Illuminate\Support\Facades\DB;

/**
 * Úloha začala export skládat (#1622): od teď běží lhůta, po které platí za ztracený ({@see CompanyExport::stuck()}).
 * Zapisuje jen systém, s každým pokusem znovu. Export, který se už nepřipravuje, nechá být.
 */
final readonly class BeginExport implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $exportId) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Začátek skládání exportu zapisuje jen systém.');
        }
        $export = LockedAggregate::find(CompanyExport::class, $this->exportId);
        if ($export->state === CompanyExport::PREPARING) {
            DB::table('company_exports')->where('id', $export->id)->update(['started_at' => now(), 'version' => DB::raw('version + 1'), 'updated_at' => now()]);
        }

        return ['export_id' => $export->id, 'state' => $export->state];
    }
}
