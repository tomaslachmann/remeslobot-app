<?php

namespace App\Domain\People\Merge;

use App\Domain\HandoverProtocols\Signing\HandoverSignatures;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Person;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use LogicException;

/**
 * Sloučení člověka `from_person_id` do `into_person_id` (#1110), zapisuje ho jen {@see MergePersons}.
 * Starý záznam zůstane a čtení přes jeho ID vede na výsledný záznam ({@see self::currentId()}).
 *
 * TODO(#1570): redakce vstupů po výmazu člověka použije i jeho stará ID ({@see self::mergedInto()}): `action_invocations.input.personId`
 * (`NamePerson`, `RecordPersonNameForms`) a ostatní záznamy nesou ID, které člověk měl v době zápisu.
 *
 * Čtecí cesty sloučené lidi vynechají ({@see self::withoutMerged()}: hledání podle jména, výpis pro přiřazení místnosti,
 * kandidáti návrhu přiřazení, diktování, Šuplík) nebo přesměrují ({@see self::currentId()}: ID z výsledku nástroje
 * i filtr záznamů podle člověka).
 *
 * Zápisy přes ID sloučeného člověka se odmítnou kódem `person_merged`, nepřesměrují se (rozhodnutí koordinátora
 * 21. 11. 2026): v modulech lidé, místnosti, zakázky, paměť, soubory, dohody s rozsahem člověka a kontakty
 * (odpověď na otázku u soukromého kontaktu; {@see UnmergedPerson}). Vložení s odkazem na člověka souběžné se
 * sloučením počká na zámek člověka.
 *
 * Výjimky se přesměrují na výsledného člověka (rozhodnutí v #1113):
 * - odchozí zpráva do místnosti sloučeného (`QueueMessage`, za přesměrováním místnosti);
 * - zápisy Báry přes `PersonTargets::certain` (`name_person`, `remember`, `draft_customer_message`);
 * - příchozí zprávy (`ReceiveMessage`: autor i místnost) a odpovědi relace výlohy (`StorefrontReplies`);
 * - rozsah stropu verdiktu (`RiskPolicy::ceilingRefusal`), souměrně se zákazníkem akce (`PersonCustomer`);
 * - systémová nabídka otázky u soukromého kontaktu (`ResolveContactConflict`).
 *
 * Sloučení spouští jen karta návrhu od Báry po souhlasu řemeslníka (`propose_person_merge`, příkaz `merge_persons`, #1113).
 *
 * @property string $id
 * @property string $company_id
 * @property string $from_person_id
 * @property string $into_person_id
 * @property string $merged_by
 */
final class PersonMerge extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'person_merges';

    protected $guarded = [];

    /**
     * ID člověka, na kterého `$personId` po sloučení vede, i přes víc sloučení za sebou (A do B,
     * pak B do C vede z A na C). ID bez sloučení (i ID, které není UUID) vrátí malými písmeny, jak
     * je; cyklus nevznikne, protože se slučuje jen do člověka, který sám sloučený není.
     */
    public static function currentId(string $personId): string
    {
        $id = strtolower($personId);
        $visited = [];

        while (Str::isUuid($id) && is_string($into = self::query()->where('from_person_id', $id)->value('into_person_id'))) {
            // Pojistka: `MergePersons` cyklus nezapíše, databáze by ho ale dovolila.
            $visited[$id] = isset($visited[$id]) ? throw new LogicException("Sloučení lidí tvoří cyklus přes {$id}.") : true;
            $id = $into;
        }

        return $id;
    }

    /**
     * ID všech, kteří se do `$personId` sloučili, i přes víc sloučení za sebou (A do B, B do C dá u C obě). Opak
     * {@see self::currentId()}: starší záznamy člověka nesou ID, které měl v době zápisu.
     *
     * @return list<string>
     */
    public static function mergedInto(string $personId): array
    {
        $found = [];
        $level = [strtolower($personId)];
        while ($level !== []) {
            /** @var list<string> $from */
            $from = self::query()->whereIn('into_person_id', $level)->orderBy('from_person_id')->pluck('from_person_id')->all();
            $level = array_values(array_diff($from, $found));
            $found = [...$found, ...$level];
        }

        return $found;
    }

    /**
     * Lidé bez těch, kteří se sloučili do jiného: jejich záznam je jen přesměrování, ne další člověk.
     *
     * @param  Builder<Person>  $persons
     * @return Builder<Person>
     */
    public static function withoutMerged(Builder $persons): Builder
    {
        return $persons->whereNotExists(fn (QueryBuilder $merges) => $merges->from('person_merges')
            ->whereColumn('person_merges.company_id', 'persons.company_id')
            ->whereColumn('person_merges.from_person_id', 'persons.id'));
    }

    /**
     * Člověk `$id` s kontakty, ve firmě volajícího a nesloučený. Cizí, sloučený nebo neexistující vyhodí
     * ModelNotFoundException (404). Bez `@throws`: Scramble by ho jinak zapsal do kontraktu routy místo 404 z middleware
     * `company`, které mají všechny routy za `company` stejné (jako u {@see HandoverSignatures}).
     */
    public static function findWithIdentifiers(string $id): Person
    {
        return self::withoutMerged(Person::query()->with('identifiers'))->findOrFail(strtolower($id));
    }

    /** Jestli je některý z lidí už sloučený do jiného. */
    public static function anyMerged(string ...$personIds): bool
    {
        return self::query()->whereIn('from_person_id', $personIds)->exists();
    }
}
