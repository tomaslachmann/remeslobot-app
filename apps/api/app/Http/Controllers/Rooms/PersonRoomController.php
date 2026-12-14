<?php

namespace App\Http\Controllers\Rooms;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\PersonRoom;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\Request;

final class PersonRoomController extends Controller
{
    /** Pro řemeslníka, když člověk nemá žádný kontakt a místnost mu nevznikne. */
    public const string NO_CONTACT = 'Tomuhle člověku není kudy napsat, nemá zapsaný kontakt. Doplň mu telefon nebo e-mail.';

    /** Pro řemeslníka, když člověk kontakt má, ale teď na něj nejde psát. */
    public const string UNREACHABLE = 'Tomuhle člověku teď není kudy napsat, zapsaný kontakt teď nejde použít.';

    public function __construct(private readonly ReachableRoom $rooms) {}

    /**
     * Místnost člověka, kam mu psát („Napsat“ v profilu, #1992).
     *
     * Pravidlo je {@see ReachableRoom::forPerson()}: má-li člověk místnost, vrátí ji, jinak ji založí, když mu jde
     * napsat na zapsaný kontakt. Zpráva se nikam neposílá, tu zařadí až „Píšu sám“ v místnosti. Člověk bez kontaktu
     * je odmítnutí `person_no_contact`, člověk s kontaktem, na který teď nejde psát, `person_unreachable`; sloučený
     * nebo cizí člověk 404. Opakovaný požadavek se stejným `Idempotency-Key` vrátí tutéž místnost.
     *
     * @return array{room_id: string}
     *
     * @throws Rejection
     */
    public function open(Request $request, string $company, string $person): array
    {
        $found = PersonMerge::withoutMerged(Person::query()->with('identifiers'))->findOrFail(strtolower($person));
        $result = $this->rooms->forPerson(Actor::tradesman(strtolower($company), UserContext::active()), $found, RequireIdempotencyKey::key($request));

        return match (true) {
            $result->roomId !== null => ['room_id' => $result->roomId],
            $result->refusal === PersonRoom::NO_CONTACT => throw new Rejection(PersonRoom::NO_CONTACT, self::NO_CONTACT),
            default => throw new Rejection(PersonRoom::UNREACHABLE, self::UNREACHABLE),
        };
    }
}
