<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Support\Registry\Named;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druh záznamu šuplíku (CONTEXT: Druh záznamu, #842): lidé, zakázky, návštěvy, později doklady,
 * platby, paměť. Každý druh je modul ve vlastní podsložce a sám říká, jak se v něm hledá, podle
 * čeho se filtruje, jak vypadá řádek výsledku, jak se čte celý záznam a co se z něj vyřazuje.
 * Obecné čtení (#843) druh jen najde v {@see RecordKinds} a o konkrétním druhu nic neví: nový
 * druh je nový modul a registrace.
 *
 * Volá se ve firmě z `CompanyContext::run()`. Text dotazu se do SQL dostane jen přes
 * {@see TextQuery} a {@see RecordQuery}, druh ho sám do dotazu neskládá (hlídá `RecordKindsTest`).
 */
interface RecordKind extends Named
{
    /**
     * Přihrádka šuplíku, do které druh patří (nápověda, kde řemeslník je).
     * TODO(#287): přihrádky ještě nejsou, proto zatím jméno přihrádky jako text.
     */
    public function section(): string;

    /** Pole, podle kterých smí {@see list()} filtrovat. */
    public function filters(): FilterSchema;

    /**
     * Nejvýš `$limit` záznamů, které odpovídají textu, od nejlepší shody.
     *
     * @return list<RecordRow>
     */
    public function search(TextQuery $query, Actor $actor, int $limit): array;

    /**
     * Stránka záznamů podle filtrů; dotaz už prošel schématem druhu ({@see RecordQuery::of()}).
     *
     * @throws Rejection kurzor není z předchozí stránky
     */
    public function list(RecordQuery $query, Actor $actor): RecordPage;

    /**
     * Celý záznam s adresami navázaných záznamů; `null`, když záznam ve firmě není nebo je vyřazený.
     *
     * @return array<string, mixed>|null
     */
    public function read(RecordAddress $address, Actor $actor): ?array;

    /**
     * Co smí druh sčítat (`get_total`, #846); druh bez součtů vrací prázdný seznam.
     *
     * @return list<Measure>
     */
    public function measures(): array;

    /**
     * Pevná hranice druhu: zúží dotaz o záznamy, které aktér vidět nesmí (omezení zpracování,
     * role). Každé hledání, výpis i čtení druhu jde přes ni. Druh, který zatím nic nevyřazuje,
     * to říká výslovně značkou {@see NothingToExclude} a dotaz vrací beze změny; jinak registr
     * nevznikne ({@see RecordKinds}).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function excluded(Builder $query, Actor $actor): Builder;
}
