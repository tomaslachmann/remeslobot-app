<?php

namespace App\Http\Resources\Rooms;

use App\Domain\Rooms\RoomMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

final class RoomUnassignmentResource extends JsonResource
{
    public static $wrap = null;

    /** @param array{room_id: string, target_room_id: string, moved_count: int, sent_ids: list<string>, possibly_sent_ids: list<string>, failed_ids: list<string>, withdrawn_ids: list<string>} $result */
    public function __construct(private readonly array $result)
    {
        parent::__construct($result);
    }

    /** @return array{room_id: string, target_room_id: string, moved_count: int, sent_messages: AnonymousResourceCollection<int, RoomMessageResource>, possibly_sent_messages: AnonymousResourceCollection<int, RoomMessageResource>, failed_messages: AnonymousResourceCollection<int, RoomMessageResource>, withdrawn_messages: AnonymousResourceCollection<int, RoomMessageResource>} */
    public function toArray(Request $request): array
    {
        $sent = $this->result['sent_ids'];
        $possible = $this->result['possibly_sent_ids'];
        $failed = $this->result['failed_ids'];
        $withdrawn = $this->result['withdrawn_ids'];
        $messages = RoomMessage::query()->where('room_id', $this->result['target_room_id'])
            ->whereIn('id', [...$sent, ...$possible, ...$failed, ...$withdrawn])->with('author.identifiers')
            ->orderBy('created_at')->orderBy('id')->get();

        return [
            'room_id' => (string) $this->result['room_id'],
            'target_room_id' => (string) $this->result['target_room_id'],
            'moved_count' => (int) $this->result['moved_count'],
            'sent_messages' => RoomMessageResource::collection($messages->whereIn('id', $sent)->values()),
            'possibly_sent_messages' => RoomMessageResource::collection($messages->whereIn('id', $possible)->values()),
            'failed_messages' => RoomMessageResource::collection($messages->whereIn('id', $failed)->values()),
            'withdrawn_messages' => RoomMessageResource::collection($messages->whereIn('id', $withdrawn)->values()),
        ];
    }
}
