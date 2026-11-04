<?php

namespace App\Http\Resources\Rooms;

use App\Domain\Rooms\RoomMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Stránka historie místnosti, od nejstarší zprávy. Když jich je `limit`, starší načte další
 * čtení s `before_id` první z nich.
 *
 * @property list<RoomMessage> $resource
 */
final class RoomMessagesResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{messages: AnonymousResourceCollection<int, RoomMessageResource>} */
    public function toArray(Request $request): array
    {
        return ['messages' => RoomMessageResource::collection($this->resource)];
    }
}
