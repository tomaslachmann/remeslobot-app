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
use App\Domain\Exports\PackOffers;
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
     * @param  bool  $offer  hotový balík místo oznámení nabídnout k poslání ({@see PackOffers}, #2442); jen když vzniká sám, ne na přání
     */
    public function __construct(public string $kind = ExportKinds::DEFAULT, public ?LocalDate $month = null, public bool $offer = false) {}

    /** @throws Rejection když export toho druhu za ten měsíc nemá smysl */
    public function handle(ActionContext $context): array
    {
        $userId = $context->actor->actsForUser() ? $context->actor->id : null;
        if ($userId === null) {
            throw new LogicException('Export spouští jen člen firmy, sám nebo přes Báru.');
        }
        $month = app(ExportKinds::class)->get($this->kind)->admit($this->month)?->__toString();
        foreach (CompanyExport::query()->where('state', CompanyExport::PREPARING)->orderBy('id')->get() as $export) {
            if ($export->stuck()) {
                // Bez zámku, ať běžící export nečeká; verze hlídá, že ho úloha mezitím nezačala skládat.
                DB::table('company_exports')->where('id', $export->id)->where('version', $export->version)
                    ->update(['state' => CompanyExport::FAILED, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);
            }
        }

        $id = (string) Str::uuid7();
        // Souběžný požadavek tu na unikátu `company_exports_one_preparing` počká a pak najde export toho prvního.
        $started = DB::table('company_exports')->insertOrIgnore([
            'id' => $id,
            'company_id' => $context->companyId(),
            'kind' => $this->kind,
            'month' => $month,
            'requested_by' => strtolower($userId),
            'state' => CompanyExport::PREPARING,
            'offers_sending' => $this->offer,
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
        if (! $this->offer) {
            // Kdo si o balík řekl, má slíbené oznámení, až bude hotový: nabídka by přišla až první pracovní den.
            DB::table('company_exports')->where('id', $running->id)->where('state', CompanyExport::PREPARING)->where('offers_sending', true)
                ->update(['offers_sending' => false, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);
        }

        return ['export_id' => $running->id, 'started' => false];
    }
}
