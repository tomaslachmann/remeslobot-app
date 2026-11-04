<?php

namespace App\Http\Resources\Rooms;

use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Rooms\Room;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Místnost pro hlavičku obrazovky (#183): člověk, se kterým se v ní mluví (`null` u místnosti
 * bez člověka, třeba skryté číslo; `name` a `initial` jsou `null`, když ho nikdo nepojmenoval),
 * a zakázky, na které jde historii zúžit, od nejnovější. Iniciálu dává {@see Person::initial()}.
 * `channels` jsou kanály, kterými jde zákazníkovi teď napsat („Píšu sám“, #180), `reply_channel`
 * výchozí z nich, nebo `null`.
 *
 * @property Room $resource
 */
final class RoomResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @param  list<Job>  $jobs
     * @param  list<string>  $channels
     */
    public function __construct(Room $room, private readonly ?Person $person, private readonly array $jobs, private readonly array $channels, private readonly ?string $replyChannel)
    {
        parent::__construct($room);
    }

    /** @return array{id: string, person: array{id: string, name: string|null, initial: string|null}|null, jobs: AnonymousResourceCollection<int, RoomJobResource>, channels: list<string>, reply_channel: string|null} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'person' => $this->person === null ? null : ['id' => $this->person->id, 'name' => $this->person->display_name, 'initial' => $this->person->initial()],
            'jobs' => RoomJobResource::collection($this->jobs),
            /** @var list<string> */
            'channels' => $this->channels,
            'reply_channel' => $this->replyChannel,
        ];
    }
}
