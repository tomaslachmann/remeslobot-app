<?php

namespace App\Domain\People\Merge;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Person;

/**
 * Stráž zápisu přes ID člověka (#1113): člověk zamčený do konce transakce akce, sloučený
 * odmítnutý kódem `person_merged`. Zápis se nepřesměruje: akce lidí i Báry se starým ID se
 * odmítnou (rozhodnutí koordinátora 21. 11. 2026); data odmítnutí nesou výsledného člověka.
 * Záznam o tom, co už odešlo, se přesměruje ({@see self::shareCurrent()}).
 * Stejně se kódem `person_erased` odmítne zápis k člověku, jehož údaje se vymazaly (#296): schválená karta ani
 * souběžný zápis mu je nevrátí; jen oprava jeho vystaveného dokladu projde ({@see self::shareEvenErased()}, #297). Zápis, který ID člověka nenese a míří na jeho zakázku, hlídá volající přes zákazníka
 * zakázky ({@see self::refuseErased()}).
 *
 * Zámek koliduje s `FOR NO KEY UPDATE`, kterým lidi zamyká {@see MergePersons}, takže zápis
 * souběžný se sloučením počká na jeho konec a sloučení po zámku uvidí. Bez zámku by souběžný
 * zápis zůstal na sloučeném záznamu: `FOR KEY SHARE` z cizího klíče se sloučením nekoliduje.
 */
final class UnmergedPerson
{
    public const string MERGED = 'person_merged';

    public const string ERASED = 'person_erased';

    /**
     * Člověk pro úpravu jeho vlastního záznamu, zamčený `FOR NO KEY UPDATE` ({@see LockedAggregate}).
     *
     * @throws Rejection
     */
    public static function lock(string $personId): Person
    {
        return self::unmerged(LockedAggregate::find(Person::class, $personId));
    }

    /**
     * Člověk pro výmaz ({@see ErasePerson}), zamčený `FOR UPDATE`: na rozdíl od {@see self::lock()} počká i na
     * souběžné vložení, které na něj odkazuje cizím klíčem. Sloučeného odmítne, už vymazaného vrátí.
     *
     * @throws Rejection
     */
    public static function lockForErasure(string $personId): Person
    {
        return self::notMerged(Person::query()->lockForUpdate()->findOrFail(strtolower($personId)));
    }

    /**
     * Člověk, na kterého zápis jiné domény odkáže (zakázka, místnost, paměť), zamčený `FOR SHARE`:
     * souběžné odkazy na téhož člověka se nečekají navzájem, sloučení ano.
     *
     * @throws Rejection
     */
    public static function share(string $personId): Person
    {
        return self::unmerged(AggregateLookup::shared(Person::class, $personId));
    }

    /**
     * {@see self::share()} pro zápis, který smí i k vymazanému, protože jeho údaje nezapisuje: oprava jeho vystaveného
     * dokladu (#297). Sloučeného odmítne jako jindy.
     *
     * @throws Rejection
     */
    public static function shareEvenErased(string $personId): Person
    {
        return self::notMerged(AggregateLookup::shared(Person::class, $personId));
    }

    /**
     * Člověk bez zámku, sloučený odmítnutý: jen tam, kde akce o sloučení ví už z jiného zámku, a zámek člověka by
     * tak jen obrátil pořadí „člověk před místností“. Místnost sloučeného přesměrovává jen sloučení pod zámkem téže
     * místnosti, takže po jejím zámku je sloučení potvrzené (`UnassignRoom`).
     *
     * @throws Rejection
     */
    public static function find(string $personId): Person
    {
        return self::unmerged(AggregateLookup::find(Person::class, $personId));
    }

    /**
     * Výsledný člověk pro záznam o tom, co už se stalo (nabídka v odeslané zprávě): sloučeného
     * přesměruje, neodmítne. Zamkne `FOR SHARE` člověka z ID a pak konec viditelné cesty sloučení
     * ({@see PersonMerge::currentId()}); mezilehlé lidi nezamyká, jsou už sloučení a nic se na nich
     * nemění. Zápis souběžný se sloučením tak počká a skončí na výsledném.
     *
     * Pořadí zámků je po cestě sloučení (sloučený, pak výsledný). `MergePersons` ale zamyká oba lidi
     * podle ID dřív, než zkontroluje `anyMerged`: opakované sloučení téže dvojice během jednoho zápisu
     * může skončit deadlockem jedné strany. Data se tím neztratí.
     * Odchozí zpráva zamyká takhle zákazníka místnosti před místností (`QueueMessage`), ve stejném pořadí
     * jako sloučení (lidé, pak místnosti, #1307).
     */
    public static function shareCurrent(string $personId): Person
    {
        $person = AggregateLookup::shared(Person::class, $personId);
        while (($current = PersonMerge::currentId($person->id)) !== $person->id) {
            $person = AggregateLookup::shared(Person::class, $current);
        }

        return $person;
    }

    /**
     * Výslední lidé k více ID najednou ({@see self::shareCurrent()} pro zápis, který odkazuje na víc lidí, třeba
     * příjem s autorem a člověkem místnosti). Bez zámku zjistí výsledné lidi a zamkne je `FOR SHARE` v pořadí podle
     * ID, stejně jako sloučení; už sloučené ID nezamyká, sloučení je nevratné. Po zámcích výsledné lidi přečte
     * znovu a když se mezitím někdo sloučil, zamkne i nové výsledné. Pořadí podle ID platí jen v prvním kole: nové
     * výsledné z dalšího kola se zamyká až po už zamčených, i když má nižší ID (řádkový zámek uvnitř transakce bez
     * savepointu uvolnit nejde). Deadlock tím hrozí jen při dalším souběžném sloučení nového výsledného, stejně
     * jako u opakovaného sloučení v {@see self::shareCurrent()}; data se neztratí.
     *
     * @param  list<string>  $personIds
     * @return array<string, Person> výsledný člověk podle ID ze vstupu (malými písmeny)
     */
    public static function shareCurrentMany(array $personIds): array
    {
        $ids = array_values(array_unique(array_map(strtolower(...), $personIds)));
        $locked = [];
        do {
            $current = array_combine($ids, array_map(PersonMerge::currentId(...), $ids));
            $pending = array_values(array_diff(array_unique($current), array_keys($locked)));
            sort($pending, SORT_STRING);
            foreach ($pending as $id) {
                $locked[$id] = AggregateLookup::shared(Person::class, $id);
            }
        } while ($pending !== []);

        return array_map(fn (string $id) => $locked[$id], $current);
    }

    /** @throws Rejection */
    public static function refuseErased(Person $person): void
    {
        if ($person->erased_at !== null) {
            throw self::erased();
        }
    }

    /**
     * Odmítnutí zápisu k vymazanému člověku, i když po něm záznam, na který zápis míří, už není. Jedinou výjimkou je
     * oprava jeho vystaveného dokladu ({@see self::shareEvenErased()}, #297): ta jeho údaje nezapisuje.
     */
    public static function erased(): Rejection
    {
        return new Rejection(self::ERASED, 'Údaje tohoto člověka jsou vymazané, nic k němu zapsat nejde.');
    }

    /** @throws Rejection */
    private static function unmerged(Person $person): Person
    {
        self::refuseErased(self::notMerged($person));

        return $person;
    }

    /** @throws Rejection */
    private static function notMerged(Person $person): Person
    {
        $current = PersonMerge::currentId($person->id);
        if ($current !== $person->id) {
            throw new Rejection(self::MERGED, 'Člověk je sloučený s jiným, zápis patří k němu.', ['person_id' => $current]);
        }

        return $person;
    }
}
