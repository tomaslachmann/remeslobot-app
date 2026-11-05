<?php

namespace App\Http\Resources\Rooms;

use App\Domain\Rooms\RoomMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/** Výsledek přiřazení: počet přesunutých zpráv a příchozí zprávy po poslední doručené odpovědi. */
final class RoomAssignmentResource extends JsonResource
{
    public static $wrap = null;

    /** @param array{room_id: string, person_id: string, moved_count: int, unanswered_ids: list<string>} $result */
    public function __construct(private readonly array $result)
    {
        parent::__construct($result);
    }

    /** @return array{room_id: string, person_id: string, moved_count: int, unanswered_messages: AnonymousResourceCollection<int, RoomMessageResource>} */
    public function toArray(Request $request): array
    {
        $messages = RoomMessage::query()->where('room_id', $this->result['room_id'])
            ->whereIn('id', $this->result['unanswered_ids'])->with('author.identifiers')
            ->orderBy('created_at')->orderBy('id')->get();

        return [
            'room_id' => (string) $this->result['room_id'],
            'person_id' => (string) $this->result['person_id'],
            'moved_count' => (int) $this->result['moved_count'],
            'unanswered_messages' => RoomMessageResource::collection($messages),
        ];
    }
}
