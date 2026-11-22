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

/**
 * Krok sloučení lidí pro místnosti a zprávy (#1112): výsledný člověk má jednu místnost se všemi zprávami.
 *
 * - Místnost sloučeného se přesune do místnosti výsledného a přesměruje na ni ({@see MoveMessages::redirect()},
 *   stejně jako přiřazení anonymní místnosti); anonymní místnosti přiřazené dřív sloučenému vedou rovnou do místnosti
 *   výsledného. Místnost výsledného vznikne, když ještě žádnou nemá. Další zprávy přes staré místnosti vedou přes
 *   {@see RoomRedirect} do místnosti výsledného; původní místnost zprávy (`origin_room_id`) zůstane.
 * - Autor zpráv sloučeného se přepíše na výsledného člověka, i ve zprávách mimo jeho místnost.
 *
 * Událost `room.assigned` krok nevydává: přesměrování je důsledek sloučení, které zapisuje `person.merged` na výsledném
 * člověku, ne přiřazení, o kterém rozhodl řemeslník u místnosti.
 *
 * Zámky: jádro sloučení drží sdílený zámek nastavení odchozích zpráv a zámky obou lidí; místnosti obou lidí
 * zamkne krok až po nich, v pořadí podle ID člověka jako {@see RoomRecords::lockMany()} (#477). Příjem a zařazení,
 * které na místnost čekaly, jdou po zámku za přesměrováním ({@see RoomRecords::lockCurrent()}). Opakované
 * doručení po sloučení pozná přes přesměrování lidí {@see InboundIdentity}.
 *
 * Jestli sloučený místnost má, se čte před zámkem: souběžný první příjem pro něj ji může založit až po sloučení.
 * Člověk bez místnosti ji po sloučení dostat nesmí; zavře to odmítnutí zápisů přes ID sloučeného (#1113).
 *
 * TODO(#1113): přesunuté zprávy nejsou vstupem tahu (`excluded_from_turn`); nezodpovězené zprávy sloučeného vrátí
 * API sloučení jako `unanswered_ids` u přiřazení místnosti, aby je aplikace ukázala a z tahu se neztratily bez stopy.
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
            MoveMessages::redirect($context, $source, $target);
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
