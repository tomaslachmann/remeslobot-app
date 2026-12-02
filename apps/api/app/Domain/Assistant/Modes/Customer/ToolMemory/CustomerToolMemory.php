<?php

namespace App\Domain\Assistant\Modes\Customer\ToolMemory;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\ToolMemory\ToolMemoryPolicy;
use App\Domain\Assistant\ToolMemory\ToolMemoryReach;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\Rooms\ReturnedAssignment;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomRedirect;
use Carbon\CarbonImmutable;

/**
 * Paměť nástrojů v rozhovoru se zákazníkem (#1662, rodič #1492). Rozhodnutí zakladatele 27. 11. 2026: „Ano, s menším
 * stropem (Doporučeno)“, jen z téhož rozhovoru s týmž zákazníkem, poslední 4 zprávy; nic z rozhovoru řemeslníka ani
 * jiných zákazníků. Režim a firmu hlídá jádro ({@see ToolMemory}), rozhovor a zákazníka dává {@see reach()}.
 *
 * Rozhovor je místnost se vším, co do ní teď vede (#1719, rozhodnutí zakladatele 1. 12. 2026: paměť se po sloučení
 * a přiřazení přenese): místnosti přiřazené a místnosti lidí do jejího člověka sloučených ({@see RoomRedirect::merged()}).
 * Záznamy se nepřepisují, nesou místnost, nad kterou tah běžel; přenos je tentýž zápis přesměrování v transakci sloučení
 * nebo přiřazení a vrácení přiřazení ho přesně vrátí: vrácená místnost odejde i se svou pamětí.
 *
 * Zákazník záznamu musí být zákazník tahu nebo člověk do něj sloučený; záznam bez zákazníka jen z anonymní místnosti,
 * která do rozhovoru vede. Záznam z doby, kdy místnost patřila jinému člověku, se tak nepřehraje nikde jinde než u něj, dokud ho má.
 *
 * Vrácení přiřazení ({@see since()}): cílová místnost měla v tazích během přiřazení zprávy cizího pisatele pod svým
 * zákazníkem, filtr člověka je neodliší. Proto se v rozhovoru, do kterého vede, z doby před vrácením nepřehraje nic,
 * ani vlastní paměť z doby před přiřazením (rozhodnutí orchestrátora 2. 12. 2026: okraj, následek je jen nové čtení).
 * Řez platí přes všechny místnosti rozhovoru, takže smíšený tah se nepřehraje ani po pozdějším sloučení. Cena: po
 * sloučení zapomene výsledný člověk i paměť spojených místností starší než poslední vrácení přiřazení v kterékoli
 * z nich (do 72 h). Vrácená místnost svou paměť z doby před přiřazením má zpátky.
 */
final class CustomerToolMemory
{
    /** 4 zprávy, nejvýš 72 hodin; blok do 6 000 znaků (asi 2 000 tokenů), jeden výsledek do 3 000 (stropy podle měření #1715: týden oken s dojezdem má kolem 2 000 znaků). */
    public static function policy(): ToolMemoryPolicy
    {
        return new ToolMemoryPolicy(turns: 4, maxAgeHours: 72, totalChars: 6000, resultChars: 3000);
    }

    /**
     * Nejpozdější vrácení přiřazení do kterékoli místnosti rozhovoru ({@see RoomRedirect::merged()}, s rezervou tahu, který
     * vrácení předběhl, #692); `null`, když se nic nevrátilo. Přes celý dosah, ne jen z aktuální místnosti: místnost
     * se smíšenými tahy po sloučení svého člověka vede do jiné a řez musí jít s ní (review #1728 B1). Čte ve firmě tahu
     * z `CompanyContext::run()` volajícího.
     */
    public static function since(AssistantTurn $turn): ?CarbonImmutable
    {
        $returned = Room::query()->whereIn('id', RoomRedirect::merged($turn->subjectId))->max('assignment_returned_at');

        return is_string($returned) ? ReturnedAssignment::latestOvertaken(CarbonImmutable::parse($returned)) : null;
    }

    /** Místnosti, které jsou teď jeden rozhovor, a jeho zákazník i lidé do něj sloučení (#1719). */
    public static function reach(AssistantTurn $turn): ToolMemoryReach
    {
        $customer = RoomCustomer::of($turn->subjectId);
        $rooms = RoomRedirect::merged($turn->subjectId);
        /** @var list<string> $anonymous */
        $anonymous = Room::query()->whereIn('id', $rooms)->whereNull('person_id')->pluck('id')->all();

        return new ToolMemoryReach($rooms, $customer === null ? [] : self::mergedInto($customer), $anonymous);
    }

    /**
     * Člověk `$personId` a všichni, kdo se do něj sloučili, i přes víc sloučení za sebou.
     *
     * @return list<string>
     */
    private static function mergedInto(string $personId): array
    {
        $people = $frontier = [strtolower($personId)];
        while ($frontier !== []) {
            /** @var list<string> $merged */
            $merged = PersonMerge::query()->whereIn('into_person_id', $frontier)->pluck('from_person_id')->all();
            $frontier = array_values(array_diff($merged, $people));
            $people = [...$people, ...$frontier];
        }

        return $people;
    }
}
