<?php

namespace App\Domain\Proposals\Subjects\Room;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Subjects\ProposalSubject;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomRedirect;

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

    public function customerId(string $id): ?string
    {
        return RoomCustomer::of($id);
    }

    /** Subjekt je sama místnost; kde je teď, když ji mezitím přiřadili, řekne {@see RoomCustomer::ofRooms()}. */
    public function roomIds(array $ids): array
    {
        return array_combine($ids, $ids);
    }

    public function ownedBySubjectUser(): bool
    {
        return false;
    }

    /** Místnost návrhu, i když ji mezitím sloučili do jiné. */
    public function cueSubject(string $id): ?CueSubject
    {
        $room = RoomRedirect::find($id);

        return $room === null ? null : CueSubject::room($room->id);
    }

    public function mergedIds(string $id): array
    {
        return RoomRedirect::merged($id);
    }
}
