<?php

namespace App\Domain\Evals\Kinds\Turn\World\Subjects\Room;

use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Evals\Kinds\Turn\World\Subjects\WorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Rooms\RoomMessage;

/**
 * Místnost zákazníka, do které přišly zprávy z `fixtures.messages`. Přepis jsou zprávy místnosti:
 * kdo psal (`customer`, `assistant`, `tradesman`), kanál a text; odchozí jsou, jak by je dostal
 * zákazník (s oznámením AI z odeslání).
 */
final readonly class RoomWorldSubject implements WorldSubject
{
    public function __construct(private string $roomId) {}

    public function type(): string
    {
        return RoomTurnSubject::NAME;
    }

    public function id(): string
    {
        return $this->roomId;
    }

    public function roomId(): ?string
    {
        return $this->roomId;
    }

    public function transcript(TurnWorld $world): array
    {
        return $world->read(fn () => array_values(RoomMessage::query()->where('room_id', $this->roomId)
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (RoomMessage $message) => ['from' => $message->author_kind->value, 'channel' => $message->channel, 'body' => $message->body])
            ->all()));
    }
}
