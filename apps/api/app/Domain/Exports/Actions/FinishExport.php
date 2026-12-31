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
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Jak dopadlo složení exportu (#71): hotový archiv s koncem platnosti, nebo neúspěch (`$expiresAt` = null). Zapisuje
 * jen systém (úloha). S hotovým archivem se v téže transakci zapíše i jeho obsah (`company_export_items`), takže obsah má
 * právě hotový export. Hotový export všech dat ukončí platnost dřívějším (zakladatel 23. 12. 2026: „nový export nahradí
 * starší“), jejich archivy pak smaže úloha. Neúspěch zařadí v téže transakci úlohu, která ho
 * řemeslníkovi oznámí ({@see BuildExport}). Export, který se už nepřipravuje, nechá být; výsledek nese stav, který platí.
 */
final readonly class FinishExport implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    /** Kolik řádků obsahu jde jedním dotazem (Postgres jich víc než 65 535 hodnot nevezme). */
    private const int CHUNK = 1000;

    /** @param  array<string, array<string, list<string>>>  $items  druh záznamu => ID, které archiv nese => co z něj chybí ({@see ExportArchive::items()}) */
    public function __construct(public string $exportId, public ?CarbonImmutable $expiresAt, public int $missing = 0, public array $items = []) {}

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
        if ($state === CompanyExport::READY) {
            $this->recordItems($export);
        }
        if ($state === CompanyExport::FAILED) {
            // Databázová fronta je na stejném spojení, stejně jako u {@see StartExport}: neúspěch bez oznámení nezůstane.
            Bus::dispatch(new BuildExport($export->company_id, $export->id));
        }
        $replaced = $state === CompanyExport::READY ? $this->replaceEarlier($export) : [];

        return ['export_id' => $export->id, 'finished' => true, 'state' => $state, 'replaced' => $replaced];
    }

    /**
     * Ukončí platnost dřívějších exportů, které nový celé obsahuje: stejný druh bez období. Balík za měsíc se nenahrazuje,
     * odkaz na něj může mít účetní a doplněk počítá s tím, co už dostala.
     *
     * @return list<string> ID nahrazených exportů, jejichž archiv se má smazat
     */
    private function replaceEarlier(CompanyExport $export): array
    {
        if ($export->month !== null) {
            return [];
        }
        /** @var list<string> $earlier */
        $earlier = CompanyExport::query()->whereKeyNot($export->id)->where('kind', $export->kind)->whereNull('month')
            ->where('state', CompanyExport::READY)->where('expires_at', '>', now())->orderBy('id')->lockForUpdate()->pluck('id')->all();
        // Celá sekunda dolů: sloupec zlomky zaokrouhluje a nahrazený export by mohl chvíli dál platit.
        DB::table('company_exports')->whereIn('id', $earlier)
            ->update(['expires_at' => now()->startOfSecond(), 'version' => DB::raw('version + 1'), 'updated_at' => now()]);

        return $earlier;
    }

    private function recordItems(CompanyExport $export): void
    {
        foreach ($this->items as $type => $records) {
            foreach (array_chunk($records, self::CHUNK, true) as $chunk) {
                DB::table('company_export_items')->insert(array_map(fn (string $id, array $missing): array => [
                    'id' => (string) Str::uuid7(),
                    'company_id' => $export->company_id,
                    'export_id' => $export->id,
                    'item_type' => $type,
                    'item_id' => $id,
                    'missing' => json_encode($missing, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ], array_keys($chunk), $chunk));
            }
        }
    }
}
