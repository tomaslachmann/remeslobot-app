<?php

namespace App\Domain\Exports\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Řemeslník (nebo Bára za něj) chce všechna data firmy (#71), nebo jiný druh exportu (balík pro účetní za měsíc, #301):
 * založí export a pošle úlohu, která ho složí. Když se tentýž export firmy už připravuje, druhý nevznikne a vrátí se
 * ten běžící (`started` = false), i při dvou požadavcích naráz.
 * Nic nejde ven: archiv si stáhne jen člen firmy. Zákazník nikdy.
 */
final readonly class StartExport implements Action, CustomerNever, FreeForUser
{
    /**
     * @param  string  $kind  jméno druhu z {@see ExportKinds}
     * @param  LocalDate|null  $month  libovolný den měsíce, za který export je; jen u druhu za období
     */
    public function __construct(public string $kind = ExportKinds::DEFAULT, public ?LocalDate $month = null) {}

    /** @throws Rejection když export toho druhu za ten měsíc nemá smysl */
    public function handle(ActionContext $context): array
    {
        $userId = $context->actor->actsForUser() ? $context->actor->id : null;
        if ($userId === null) {
            throw new LogicException('Export spouští jen člen firmy, sám nebo přes Báru.');
        }
        $month = app(ExportKinds::class)->get($this->kind)->admit($this->month)?->__toString();
        // TODO(#1622): lhůta zaseknutí běží od založení exportu, ne od začátku skládání. Export, který ve frontě `exports`
        // (jeden worker pro všechny firmy) čeká déle, tu další spuštění označí za neúspěšný a jeho úloha pak skončí bez
        // oznámení. Exporty i balíky už spouští i Bára (#1624, #1626); než bude firem tolik, aby fronta čekala hodiny, má se lhůta měřit od začátku skládání.
        // Prvního ráno navíc `MonthlyPackCommand` (#1625) zařadí balíky všech firem jednoho pásma naráz, takže fronta naroste skokem.
        DB::table('company_exports')->where('state', CompanyExport::PREPARING)->where('created_at', '<', CompanyExport::stuckBefore())
            ->update(['state' => CompanyExport::FAILED, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);

        $id = (string) Str::uuid7();
        // Souběžný požadavek tu na unikátu `company_exports_one_preparing` počká a pak najde export toho prvního.
        $started = DB::table('company_exports')->insertOrIgnore([
            'id' => $id,
            'company_id' => $context->companyId(),
            'kind' => $this->kind,
            'month' => $month,
            'requested_by' => strtolower($userId),
            'state' => CompanyExport::PREPARING,
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
        if ($started) {
            // Databázová fronta je na stejném spojení: export a úloha se commitnou spolu, nebo vůbec. Úloha jde vlastní
            // frontou exportů ({@see BuildExport::QUEUE}), ať za ní nečekají zprávy zákazníkům a push.
            Bus::dispatch(new BuildExport($context->companyId(), $id));

            return ['export_id' => $id, 'started' => true];
        }

        // Běžící export je ten poslední; když mezitím doběhl, vrátí se hotový.
        $running = CompanyExport::newest($this->kind, $month) ?? throw new LogicException('Export, na kterém se nový zastavil, zmizel.');

        return ['export_id' => $running->id, 'started' => false];
    }
}
