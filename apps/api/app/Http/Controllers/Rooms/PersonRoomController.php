<?php

namespace App\Http\Controllers\Rooms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Domain\Rooms\RoomCustomer;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\Request;
use LogicException;

final class PersonRoomController extends Controller
{
    /** Pro řemeslníka, když člověku není kudy napsat a místnost mu nevznikne. */
    public const string NO_CONTACT = 'Tomuhle člověku není kudy napsat, nemá zapsaný kontakt. Doplň mu telefon nebo e-mail.';

    public function __construct(private readonly ReachableRoom $rooms) {}

    /**
     * Místnost člověka, kam mu psát („Napsat“ v profilu, #1992).
     *
     * Má-li člověk místnost, vrátí ji. Jinak ji založí, když mu jde napsat na zapsaný kontakt (stejná definice jako
     * u karet se zprávou za řemeslníka); zpráva se nikam neposílá, tu zařadí až „Píšu sám“ v místnosti. Člověk bez
     * kontaktu je odmítnutí `no_contact`, sloučený nebo cizí člověk 404. Opakovaný požadavek se stejným
     * `Idempotency-Key` vrátí tutéž místnost.
     *
     * @return array{room_id: string}
     *
     * @throws Rejection
     */
    public function open(Request $request, Actions $actions, string $company, string $person): array
    {
        $found = PersonMerge::withoutMerged(Person::query())->findOrFail(strtolower($person));
        if (RoomCustomer::roomIdOfPerson($found->id) === null && ! $this->rooms->reaches($found->id)) {
            throw new Rejection('no_contact', self::NO_CONTACT);
        }
        $result = $actions->run(Actor::tradesman(strtolower($company), UserContext::active()), new OpenPersonRoom($found->id), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        $room = $result->data['room_id'] ?? null;

        return ['room_id' => is_string($room) ? $room : throw new LogicException('Otevření místnosti nevrátilo její ID.')];
    }
}
