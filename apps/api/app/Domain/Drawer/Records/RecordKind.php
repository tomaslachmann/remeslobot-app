<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Support\Registry\Named;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druh záznamu šuplíku (CONTEXT: Druh záznamu, #842): lidé, zakázky, návštěvy, paměť, později
 * doklady a platby. Každý druh je modul ve vlastní podsložce a sám říká, jak se v něm hledá, podle
 * čeho se filtruje, jak vypadá řádek výsledku, jak se čte celý záznam a co se z něj vyřazuje.
 *
 * Záznamy se čtou jen přes {@see RecordKinds} (`search`, `list`, `read`, `row`): registr vezme
 * {@see source()}, zúží ho o pevnou hranici {@see excluded()} a teprve takový dotaz druhu podá.
 * Druh tak na hranici zapomenout nemůže a obecné čtení (#843) o konkrétním druhu nic neví: nový
 * druh je nový modul a registrace.
 *
 * Text dotazu se do SQL dostane jen přes {@see TextQuery} a {@see RecordQuery}, druh ho sám do
 * dotazu neskládá (hlídá `RecordKindsTest`).
 *
 * @template TModel of Model
 */
interface RecordKind extends Named
{
    /**
     * Jméno přihrádky šuplíku, do které druh patří (nápověda, kde řemeslník je): jméno modulu
     * z registru přihrádek (`Sections`, #287), třeba `people`.
     * Je to text, ne typ: že jméno patří existující přihrádce, hlídá u zaregistrovaných druhů
     * test (`tests/Feature/Drawer/DrawerEntryTest.php`), ne sestavení registru.
     */
    public function section(): string;

    /** Pole, podle kterých jde druh filtrovat, při výpisu i při hledání textem. */
    public function filters(): FilterSchema;

    /**
     * Všechny záznamy druhu, které aktérovi patří k ruce (návštěvy jen jeho), ještě bez pevné
     * hranice: tu přidá registr. Volá ho jen {@see RecordKinds}.
     *
     * @return Builder<TModel>
     */
    public function source(Actor $actor): Builder;

    /**
     * Záznamy, které odpovídají textu a filtrům dotazu, od nejlepší shody: nejvýš `limit` řádků
     * a počet všech shod ({@see RecordQuery::top()}).
     *
     * @param  Builder<TModel>  $records  záznamy druhu už s pevnou hranicí
     */
    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage;

    /**
     * Stránka záznamů podle filtrů dotazu ({@see RecordQuery::page()}).
     *
     * @param  Builder<TModel>  $records  záznamy druhu už s pevnou hranicí
     *
     * @throws Rejection kurzor není z předchozí stránky tohoto dotazu, nebo si dotaz řekl o směr k pořadí druhu, které směr nemá
     */
    public function list(Builder $records, RecordQuery $query): RecordPage;

    /**
     * Celý záznam s adresami navázaných záznamů; `null`, když mezi `$records` není (jiná firma,
     * neexistuje, je vyřazený). Navázané záznamy jiného druhu (návštěvy u zakázky) vybírá druh
     * pro `$actor` stejně, jako by je četl jejich druh. Co je jen pro aplikaci ke kreslení, ne pro
     * Báru, druh obalí do {@see AppOnly}: aplikace to dostane rozbalené, model bez toho
     * ({@see RecordKinds::readForModel()}).
     *
     * @param  Builder<TModel>  $records  záznamy druhu už s pevnou hranicí
     * @param  Actor  $actor  za koho se čte
     * @return array<string, mixed>|null
     */
    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array;

    /**
     * Řádek načteného záznamu, stejný, jaký dává hledání a výpis. Záznam podle adresy najde
     * registr mezi záznamy s pevnou hranicí ({@see RecordKinds::row()}); druh ho jen popíše.
     *
     * @param  TModel  $record
     */
    public function rowOf(Model $record): RecordRow;

    /**
     * Co smí druh sčítat (`get_total`, #846); druh bez součtů vrací prázdný seznam.
     *
     * @return list<Measure>
     */
    public function measures(): array;

    /**
     * Pevná hranice druhu: zúží dotaz o záznamy, které aktér vidět nesmí (omezení zpracování,
     * role). Volá ji registr před každým hledáním, výpisem i čtením, celého záznamu i řádku.
     * Druh, který zatím nic nevyřazuje, to říká výslovně značkou {@see NothingToExclude} a dotaz
     * vrací beze změny; jinak registr nevznikne a aplikace nenastartuje ({@see RecordKinds}).
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function excluded(Builder $query, Actor $actor): Builder;
}
