<?php

namespace App\Http\Controllers\Rooms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Person;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Room;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Rooms\OwnerRoomRequest;
use App\Http\Requests\Rooms\RoomAssignmentRequest;
use App\Http\Requests\Rooms\RoomPersonRequest;
use App\Http\Resources\Rooms\RoomAssignmentResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\Request;
use LogicException;

final class RoomAssignmentController extends Controller
{
    /**
     * Lidé firmy pro přiřazení místnosti; stránky v pořadí ID.
     *
     * @return array{people: list<array{id: string, name: string|null, identifier: string|null}>, next_after: string|null}
     */
    public function people(Request $request, string $company, string $room): array
    {
        OwnerRoomRequest::requireOwner($request);
        AggregateLookup::find(Room::class, $room);
        $request->validate(['after' => ['sometimes', 'uuid']]);
        $after = $request->input('after');
        $query = Person::query()->with('identifiers')->orderBy('id');
        if (is_string($after)) {
            $query->where('id', '>', strtolower($after));
        }
        $people = $query->limit(51)->get();
        $more = $people->count() > 50;
        $page = $people->take(50);
        $items = array_values($page->map(fn (Person $person) => ['id' => $person->id, 'name' => $person->display_name, 'identifier' => $person->shownIdentifier()])->all());

        return ['people' => $items, 'next_after' => $more ? $page->last()?->id : null];
    }

    /**
     * Založí člověka pro přiřazení. Opakování se stejným klíčem vrací původní ID.
     *
     * @return array{person_id: string}
     *
     * @throws Rejection
     */
    public function createPerson(RoomPersonRequest $request, Actions $actions, string $company, string $room): array
    {
        OwnerRoomRequest::requireOwner($request);
        AggregateLookup::find(Room::class, $room);
        $result = $actions->run(self::actor($company), new CreatePerson($request->string('name')->value()), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        $id = $result->data['person_id'] ?? null;
        if (! is_string($id)) {
            throw new LogicException('Založení člověka nevrátilo jeho ID.');
        }

        return ['person_id' => (string) $id];
    }

    /**
     * Přiřadí anonymní místnost a vrátí počet zpráv a zprávy bez přímé doručené odpovědi.
     *
     * @throws Rejection
     */
    public function assign(RoomAssignmentRequest $request, Actions $actions, string $company, string $room): RoomAssignmentResource
    {
        OwnerRoomRequest::requireOwner($request);
        $result = $actions->run(self::actor($company), new AssignRoom($room, $request->string('person_id')->value()), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        /** @var array{room_id: string, person_id: string, moved_count: int, unanswered_ids: list<string>} $data */
        $data = $result->data;

        return new RoomAssignmentResource($data);
    }

    private static function actor(string $company): Actor
    {
        return Actor::tradesman(strtolower($company), UserContext::active());
    }
}
