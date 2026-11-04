<?php

namespace App\Http\Controllers\Rooms;

use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\People\Person;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomTimeline;
use App\Http\Controllers\Controller;
use App\Http\Requests\Rooms\RoomMessagesRequest;
use App\Http\Resources\Rooms\RoomMessagesResource;
use App\Http\Resources\Rooms\RoomResource;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Místnost se zákazníkem v aplikaci (#183): kdo v ní je, na které zakázky jde historii zúžit,
 * a historie zpráv s autorem a kanálem. Čte se ve firmě z požadavku; místnost ani zakázka jiné
 * firmy pod RLS neexistuje (404).
 */
final class RoomController extends Controller
{
    public function __construct(private readonly RoomTimeline $timeline, private readonly JobLookup $jobs) {}

    /**
     * Místnost: člověk, se kterým se v ní mluví, a zakázky, na které jde historii zúžit.
     *
     * Zakázky jsou všechny zakázky člověka místnosti (i uzavřené) a zakázky, o kterých se
     * v místnosti mluvilo, od nejnovější. Místnost bez člověka (skryté číslo) má `person` null.
     */
    public function show(string $company, string $room): RoomResource
    {
        $found = self::room($room);
        $person = $found->person_id === null ? null : Person::query()->find($found->person_id);

        return new RoomResource($found, $person, $this->jobsOf($found));
    }

    /**
     * Historie místnosti od nejstarší zprávy, napříč zakázkami a kanály.
     *
     * Bez `before_id` přijde nejnovějších `limit` zpráv (výchozí 50, nejvýš 100); starší načte
     * další čtení s `before_id` první vrácené zprávy. S `job_id` jsou to jen zprávy kapitoly té
     * zakázky; zakázka, která do místnosti nepatří, je 404. Odchozí zpráva, která k zákazníkovi
     * nedošla a nedojde (vrácená, stažená, neodeslaná), v historii není.
     */
    public function messages(RoomMessagesRequest $request, string $company, string $room): RoomMessagesResource
    {
        $found = self::room($room);
        $jobId = $request->jobId();
        if ($jobId !== null && ! in_array($jobId, array_map(fn (Job $job) => $job->id, $this->jobsOf($found)), true)) {
            throw new NotFoundHttpException;
        }
        $messages = $this->timeline->history($found->id, $jobId, $request->beforeId(), $request->limit());
        (new Collection($messages))->load('author');

        return new RoomMessagesResource($messages);
    }

    private static function room(string $id): Room
    {
        return Room::query()->findOrFail(strtolower($id));
    }

    /** @return list<Job> */
    private function jobsOf(Room $room): array
    {
        return $this->jobs->inRoom($room->person_id, $this->timeline->jobIds($room->id));
    }
}
