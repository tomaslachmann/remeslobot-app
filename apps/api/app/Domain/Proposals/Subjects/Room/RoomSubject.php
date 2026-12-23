<?php

namespace App\Domain\Proposals\Subjects\Room;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomRedirect;
use Illuminate\Database\Eloquent\Builder;

/**
 * Návrh v místnosti (CONTEXT: Místnost): odpověď zákazníkovi, předání, otázka k zákazníkovi.
 * Tah parťáka v místnosti (#29) na rozhodnutí naváže podle `proposal.settled`.
 */
final readonly class RoomSubject implements SubjectsOfPersons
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

    /** Místnosti lidí i s místnostmi, které do nich vedou přesměrováním (přiřazená místnost bez člověka, #619). */
    public function idsOfPersons(array $personIds): array
    {
        $rooms = Room::query()->whereIn('person_id', $personIds)->orderBy('id')->get(['id'])->map(fn (Room $room): array => RoomRedirect::merged($room->id))->all();

        return array_values(array_unique(array_merge([], ...$rooms)));
    }

    /**
     * Návrhy, které v místnosti `$roomId` čekají na rozhodnutí řemeslníka ({@see ProposalStatus::open()}), i v místnostech
     * s ní sloučených: návrh zůstává v místnosti, kde vznikl ({@see self::mergedIds()}). Čte ve firmě z kontextu volajícího.
     *
     * @return Builder<Proposal>
     */
    public static function openIn(string $roomId): Builder
    {
        return self::in($roomId)->whereIn('status', ProposalStatus::open());
    }

    /**
     * Všechny návrhy k místnosti `$roomId` (i sloučeným), čekající i vyřízené.
     *
     * @return Builder<Proposal>
     */
    public static function in(string $roomId): Builder
    {
        return Proposal::query()->where('subject_type', self::NAME)->whereIn('subject_id', RoomRedirect::merged($roomId));
    }
}
