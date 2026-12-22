<?php

namespace App\Domain\Exports\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Řemeslník (nebo Bára za něj) chce všechna data firmy (#71): založí export a pošle úlohu, která ho složí. Když se
 * export firmy už připravuje, druhý nevznikne a vrátí se ten běžící (`started` = false), i při dvou požadavcích naráz.
 * Nic nejde ven: archiv si stáhne jen člen firmy. Zákazník nikdy.
 */
final readonly class StartExport implements Action, CustomerNever, FreeForUser
{
    /** Export, který se připravuje déle, nemá kdo dokončit (ztracená úloha): nesmí blokovat další. */
    public const int STUCK_AFTER_HOURS = 2;

    public function handle(ActionContext $context): array
    {
        $userId = $context->actor->actsForUser() ? $context->actor->id : null;
        if ($userId === null) {
            throw new LogicException('Export spouští jen člen firmy, sám nebo přes Báru.');
        }
        DB::table('company_exports')->where('state', CompanyExport::PREPARING)->where('created_at', '<', now()->subHours(self::STUCK_AFTER_HOURS))
            ->update(['state' => CompanyExport::FAILED, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);

        $id = (string) Str::uuid7();
        // Souběžný požadavek tu na unikátu `company_exports_one_preparing` počká a pak najde export toho prvního.
        $started = DB::table('company_exports')->insertOrIgnore([
            'id' => $id,
            'company_id' => $context->companyId(),
            'requested_by' => strtolower($userId),
            'state' => CompanyExport::PREPARING,
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
        if ($started) {
            // Databázová fronta je na stejném spojení: export a úloha se commitnou spolu, nebo vůbec.
            Bus::dispatch(new BuildExport($context->companyId(), $id));

            return ['export_id' => $id, 'started' => true];
        }

        return ['export_id' => CompanyExport::query()->where('state', CompanyExport::PREPARING)->firstOrFail()->id, 'started' => false];
    }
}
