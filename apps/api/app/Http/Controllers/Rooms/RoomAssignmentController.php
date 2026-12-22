<?php

namespace App\Http\Controllers\Rooms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\Unassignment\UnassignmentPreview;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Rooms\OwnerRoomRequest;
use App\Http\Requests\Rooms\RoomAssignmentRequest;
use App\Http\Requests\Rooms\RoomPersonRequest;
use App\Http\Resources\Rooms\RoomAssignmentResource;
use App\Http\Resources\Rooms\RoomUnassignmentResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\Request;
use LogicException;

final class RoomAssignmentController extends Controller
{
    /**
     * Lidé firmy pro přiřazení místnosti.
     *
     * Stránka má nejvýše 50 lidí v pořadí ID. `after` je poslední ID předchozí stránky; `next_after` je kurzor další stránky nebo null.
     *
     * @return array{people: list<array{id: string, name: string|null, identifier: string|null}>, next_after: string|null}
     */
    public function people(Request $request, string $company, string $room): array
    {
        OwnerRoomRequest::requireOwner($request);
        AggregateLookup::find(Room::class, $room);
        $request->validate(['after' => ['sometimes', 'uuid']]);
        $after = $request->input('after');
        // Sloučený člověk je jen přesměrování, místnost se mu přiřadit nedá (#1113).
        $query = PersonMerge::withoutMerged(Person::query()->with('identifiers'))->orderBy('id');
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
     * Založí zákazníka pro přiřazení.
     *
     * Opakování se stejným klíčem vrací původní ID; již přiřazená místnost odmítne nový požadavek s `room_already_assigned`.
     *
     * @return array{person_id: string}
     *
     * @throws Rejection
     */
    public function createPerson(RoomPersonRequest $request, Actions $actions, string $company, string $room): array
    {
        $source = AggregateLookup::find(Room::class, strtolower($room));
        $actor = self::actor($company);
        $key = RequireIdempotencyKey::key($request);
        $action = new CreatePerson($request->string('name')->value(), roles: [PersonRole::Customer]);
        /** @var array<string, mixed> $input */
        $input = get_object_vars($action);
        $result = $actions->completedWith($actor, CreatePerson::class, $key, $input);
        if ($result === null) {
            if ($source->person_id !== null || $source->assigned_room_id !== null) {
                throw AssignRoom::alreadyAssigned();
            }
            $result = $actions->run($actor, $action, $key);
        }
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
     * Přiřadí anonymní místnost.
     *
     * Již přiřazenou místnost odmítne s `room_already_assigned`. `moved_count` je počet zpráv v historii; `unanswered_messages` jsou příchozí zprávy po poslední doručené odpovědi. Opakování vrací původní počet a ID, ale aktuální texty zpráv stále dostupných v cílové místnosti.
     *
     * @throws Rejection
     */
    public function assign(RoomAssignmentRequest $request, Actions $actions, string $company, string $room): RoomAssignmentResource
    {
        $result = $actions->run(self::actor($company), new AssignRoom(strtolower($room), strtolower($request->string('person_id')->value())), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        /** @var array{room_id: string, person_id: string, moved_count: int, unanswered_ids: list<string>} $data */
        $data = $result->data;

        return new RoomAssignmentResource($data);
    }

    /**
     * Náhled vrácení přiřazení původní místnosti.
     *
     * Co by vrácení teď udělalo, ve tvaru jeho výsledku; nic nezmění. `moved_count` je počet zpráv z historie, které by se vrátily (bez těch, které řemeslník vzal zpět), `withdrawn_messages` jsou zařazené odpovědi parťáka, které by se zastavily. Než řemeslník potvrdí, může zpráva odejít: platí až výsledek vrácení. Nepřiřazená místnost vrátí `room_not_assigned`, místnost sloučeného člověka `person_merged`.
     *
     * @throws Rejection
     */
    public function preview(Request $request, string $company, string $room): RoomUnassignmentResource
    {
        OwnerRoomRequest::requireOwner($request);

        return new RoomUnassignmentResource(UnassignmentPreview::of(strtolower($room)));
    }

    /**
     * Vrátí přiřazení původní místnosti.
     *
     * Zprávy odeslané z cílové místnosti (i možná odeslané) v ní zůstanou. Zařazené odpovědi parťáka na vracené vstupy se zastaví a ukáže je `withdrawn_messages`. Nový požadavek na nepřiřazenou místnost vrátí `room_not_assigned`.
     *
     * @throws Rejection
     */
    public function unassign(Request $request, Actions $actions, string $company, string $room): RoomUnassignmentResource
    {
        OwnerRoomRequest::requireOwner($request);
        $result = $actions->run(self::actor($company), new UnassignRoom(strtolower($room)), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        /** @var array{room_id: string, target_room_id: string, moved_count: int, sent_ids: list<string>, possibly_sent_ids: list<string>, withdrawn_ids: list<string>} $data */
        $data = $result->data;

        return new RoomUnassignmentResource($data);
    }

    private static function actor(string $company): Actor
    {
        return Actor::tradesman(strtolower($company), UserContext::active());
    }
}
