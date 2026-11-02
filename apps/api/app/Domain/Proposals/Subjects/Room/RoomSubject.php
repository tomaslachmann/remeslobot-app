<?php

namespace App\Domain\Proposals\Subjects\Room;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Proposals\Subjects\ProposalSubject;
use App\Domain\Rooms\Room;

/**
 * Návrh v místnosti (CONTEXT: Místnost): odpověď zákazníkovi, předání, otázka k zákazníkovi.
 * Tah parťáka v místnosti (#29) na rozhodnutí naváže podle `proposal.settled`.
 */
final readonly class RoomSubject implements ProposalSubject
{
    public const string NAME = 'room';

    public function name(): string
    {
        return self::NAME;
    }

    public function assertExists(string $id): void
    {
        AggregateLookup::find(Room::class, $id);
    }
}
