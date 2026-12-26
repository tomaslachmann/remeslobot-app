<?php

namespace App\Domain\Exports\Kinds\AccountantPack\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Krok výmazu člověka pro balíky pro účetní (#2431, ADR 0040): tabulka nákladů v archivu nese popis nákladu a název zakázky,
 * které výmaz jinde smaže. Balík, který účetní neodešel, proto přestane platit a archiv smaže {@see DiscardErasedPack}; na
 * další pokyn se sestaví nový, už bez nich. Právě připravovaný skončí jako neúspěšný, protože údaje mohl přečíst před výmazem.
 *
 * Zahodí všechny neodeslané balíky firmy, i ty, ve kterých vymazaný nebyl: archiv neříká, koho nese, a nový se složí za chvíli.
 * Odeslaný (i na cestě) zůstává do konce platnosti odkazu, účetní ho má jako podklad k dokladům.
 */
final readonly class PacksErasureStep implements ErasureStep
{
    public function name(): string
    {
        return 'accountant_packs';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $packs = CompanyExport::query()->where('kind', AccountantPack::NAME)->whereIn('state', [CompanyExport::PREPARING, CompanyExport::READY])
            ->where(fn (Builder $valid) => $valid->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderBy('id')->lockForUpdate()->get();
        foreach ($packs as $pack) {
            if (SharePack::messageWith($pack->id) !== null) {
                continue;
            }
            $preparing = $pack->state === CompanyExport::PREPARING;
            DB::table('company_exports')->where('id', $pack->id)->update([
                // Celá sekunda dolů: sloupec zlomky zaokrouhluje a balík by mohl chvíli dál platit.
                ...($preparing ? ['state' => CompanyExport::FAILED] : ['expires_at' => now()->startOfSecond()]),
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);
            dispatch(new DiscardErasedPack($pack->company_id, $pack->id, $preparing))->afterCommit();
        }
    }
}
