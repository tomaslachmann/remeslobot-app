<?php

namespace App\Domain\Exports\Kinds\AccountantPack;

use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\Exports\Messages\PackGaps;
use App\Domain\Exports\Messages\UnsentMonths;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;

/**
 * Co do balíku patří a jak se o tom v tabulce píše, jedním pravidlem pro doklady i náklady: záznamy měsíce a doplňky.
 * Doplněk je starší záznam, za jehož měsíc už účetní balík dostala a který jí nepřinesl balík jiného měsíce. Počítá se jen
 * odeslaný balík ({@see SharePack::sentPacks()}; zakladatel 26. 12. 2026, #2473: „Ano, jako doplněk (Doporučeno)“): z balíku,
 * který jen vznikl, účetní nic nemá. Co balík nese, říká jeho zapsaný obsah, ne časy: záznam, který balík minul, přijde
 * příště, a znovu složený balík svůj doplněk neztratí, dokud ho mezitím neodeslal balík jeho měsíce.
 *
 * Záznam, ze kterého něco chybí, se zabalí s tím, co má, tabulka řekne „chybí …“ a do dalších balíků se nevrací
 * (rozhodnutí zakladatele 22. 12. 2026: „Zabalit, co je, a říct to“). Celý ho dá znovu složený balík téhož měsíce.
 */
final class PackItems
{
    /**
     * Zúží `$records` na záznamy balíku za měsíc `$month`. Volá se v kontextu firmy.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $records
     * @param  LocalDate  $month  první den měsíce
     * @param  string  $type  druh záznamu v obsahu exportu
     * @param  literal-string  $day  výraz SQL: den, podle kterého záznam patří do měsíce
     * @param  list<string>  $bindings  hodnoty do výrazu `$day`
     * @return Builder<TModel>
     */
    public static function of(Builder $records, LocalDate $month, string $type, string $day, array $bindings = []): Builder
    {
        $model = $records->getModel();
        $carriers = fn (QueryBuilder $query): QueryBuilder => self::sent($query, $model)->join('company_export_items as item', function (JoinClause $join): void {
            $join->on('item.company_id', '=', 'pack.company_id')->on('item.export_id', '=', 'pack.id');
        })->where('item.item_type', $type)->whereColumn('item.item_id', $model->getQualifiedKeyName());

        return $records->whereRaw("{$day} < ?", [...$bindings, (string) AccountantPack::next($month)])->where(fn (Builder $wanted) => $wanted
            ->whereRaw("{$day} >= ?", [...$bindings, (string) $month])
            ->orWhere(fn (Builder $supplement) => $supplement
                ->whereExists(fn (QueryBuilder $query) => self::sent($query, $model)->whereRaw("pack.month = date_trunc('month', {$day})::date", $bindings))
                ->whereNotExists(fn (QueryBuilder $query) => $carriers($query)->where('pack.month', '<>', (string) $month))));
    }

    /**
     * Měsíce před `$month`, které mají vlastní záznam z `$records` a za které účetní žádný balík nedostala. Do doplňku nejdou,
     * řemeslníkovi je připomene {@see UnsentMonths}. Parametry jako {@see self::of()}, volá se v kontextu firmy.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $records
     * @param  literal-string  $day
     * @param  list<string>  $bindings
     * @return list<string> první dny měsíců, `Y-m-d`
     */
    public static function unsentMonths(Builder $records, LocalDate $month, string $day, array $bindings = []): array
    {
        $model = $records->getModel();
        /** @var list<string> $months */
        $months = $records->whereRaw("{$day} < ?", [...$bindings, (string) $month])
            ->whereNotExists(fn (QueryBuilder $query) => self::sent($query, $model)->whereRaw("pack.month = date_trunc('month', {$day})::date", $bindings))
            ->distinct()->selectRaw("date_trunc('month', {$day})::date::text as month", $bindings)->toBase()->pluck('month')->all();

        return $months;
    }

    /** Balíky (`pack`), které účetní firmy záznamu `$model` dostala ({@see SharePack::sentPacks()}). */
    private static function sent(QueryBuilder $query, Model $model): QueryBuilder
    {
        return $query->from('company_exports as pack')->selectRaw('1')->whereColumn('pack.company_id', $model->qualifyColumn('company_id'))
            ->where('pack.kind', AccountantPack::NAME)->whereIn('pack.id', SharePack::sentPacks());
    }

    /** Měsíc, za který je záznam se dnem `$day` v balíku za `$month` doplněk; záznam toho měsíce doplněk není. */
    public static function supplementFor(LocalDate $day, LocalDate $month): ?string
    {
        return $day->compare($month) < 0 ? PackClaim::spoken($day) : null;
    }

    /** @param  list<string>  $missing  co ze záznamu v balíku chybí */
    public static function note(array $missing): string
    {
        return PackGaps::note($missing);
    }
}
