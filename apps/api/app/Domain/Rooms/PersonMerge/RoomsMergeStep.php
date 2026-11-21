<?php

namespace App\Domain\Rooms\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;
use App\Domain\Rooms\Internal\InboundIdentity;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MoveMessages;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;

/**
 * Krok sloučení lidí pro místnosti a zprávy (#1112): výsledný člověk má jednu místnost se všemi zprávami.
 *
 * - Místnost sloučeného se přesune do místnosti výsledného ({@see MoveMessages::between()}, stejně jako přiřazení
 *   anonymní místnosti) a dostane `assigned_room_id` na ni. Místnost výsledného vznikne, když ještě žádnou nemá.
 *   Další zprávy přes starou místnost i přes anonymní místnosti přiřazené dřív sloučenému vedou přes
 *   {@see RoomRedirect} do místnosti výsledného; původní místnost zprávy (`origin_room_id`) zůstane.
 * - Autor zpráv sloučeného se přepíše na výsledného člověka, i ve zprávách mimo jeho místnost.
 *
 * Zámky: jádro sloučení drží sdílený zámek nastavení odchozích zpráv a zámky obou lidí; místnosti obou lidí
 * zamkne krok až po nich, v pořadí podle ID člověka jako {@see RoomRecords::lockMany()} (#477). Opakované
 * doručení po sloučení pozná přes přesměrování lidí {@see InboundIdentity}.
 */
final readonly class RoomsMergeStep implements MergeStep
{
    public const string NAME = 'rooms';

    public function name(): string
    {
        return self::NAME;
    }

    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        if (Room::query()->where('person_id', $from->id)->exists()) {
            $rooms = self::lockedRooms($context, $from->id, $into->id);
            [$source, $target] = [$rooms[$from->id], $rooms[$into->id]];
            MoveMessages::between($context, $source, $target);
            $source->update(['assigned_room_id' => $target->id, 'assigned_at' => app(RoomTimeline::class)->clock()->format('Y-m-d H:i:s.uP')]);
        }
        RoomMessage::query()->where('author_person_id', $from->id)->update(['author_person_id' => $into->id]);
    }

    /**
     * Místnosti lidí `$personIds` pod zámkem, v pořadí podle ID; chybějící místnost vznikne.
     *
     * @return array<string, Room> podle ID člověka
     */
    private static function lockedRooms(ActionContext $context, string ...$personIds): array
    {
        sort($personIds, SORT_STRING);
        $rooms = [];
        foreach ($personIds as $personId) {
            $rooms[$personId] = RoomRecords::forPerson($context, $personId);
        }

        return $rooms;
    }
}
