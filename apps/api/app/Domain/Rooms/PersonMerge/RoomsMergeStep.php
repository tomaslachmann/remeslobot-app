<?php

namespace App\Domain\Rooms\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Merge\SummarizesMerge;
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
 * Jestli sloučený místnost má, se čte před zámkem místnosti, ale pod zámky lidí: příjem, zařazení i přiřazení zamykají
 * člověka před místností a sloučeného vedou na výsledného, nebo odmítnou, takže sloučenému místnost nevznikne (#1113).
 *
 * Přesunuté zprávy nejsou vstupem tahu (`excluded_from_turn`): nezodpovězené zprávy sloučeného vrátí sloučení
 * ve výsledku jako `unanswered_ids`, stejně jako přiřazení místnosti, aby je aplikace ukázala a z tahu se neztratily
 * bez stopy (#1113). Čtou se pod zámky lidí: příjem i zařazení zprávy zamykají člověka před místností.
 */
final readonly class RoomsMergeStep implements MergeStep, SummarizesMerge
{
    public const string NAME = 'rooms';

    public function name(): string
    {
        return self::NAME;
    }

    /** @return array{unanswered_ids: list<string>} */
    public function summary(Person $from, Person $into): array
    {
        $roomId = Room::query()->where('person_id', $from->id)->value('id');

        return ['unanswered_ids' => is_string($roomId) ? app(RoomTimeline::class)->assignmentSummary($roomId)['unanswered_ids'] : []];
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
