<?php

namespace App\Domain\Rooms\Channels\Storefront;

use App\Domain\Events\EventLog;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

final readonly class StorefrontReplies
{
    /** Tolik zpráv se pošle najednou; gateway při plné stránce čte hned dál (`PAGE_SIZE` tam). */
    private const int PAGE_SIZE = 50;

    public function __construct(private StorefrontMessages $messages, private EventLog $log) {}

    /**
     * Jen potvrzeně odeslané zprávy navázané na vstup téže relace výlohy. Přesměrování místnosti
     * nepřebíráme. Kurzor je pozice logu, aby později odeslaná starší zpráva nebyla přeskočena.
     *
     * @return array{room_id: string|null, messages: list<array{id: string, text: string, cursor: string}>}
     */
    public function since(string $companyId, string $session, string $after): array
    {
        $personId = $this->messages->personId($companyId, $session);
        if ($personId === null) {
            return ['room_id' => null, 'messages' => []];
        }

        return CompanyContext::run($companyId, function () use ($personId, $after): array {
            $room = Room::query()->where('person_id', $personId)->whereNull('assigned_room_id')->first();

            return [
                'room_id' => $room?->id,
                'messages' => $room === null ? [] : $this->replies($room->id, $personId, $after),
            ];
        });
    }

    /** @return list<array{id: string, text: string, cursor: string}> */
    private function replies(string $roomId, string $personId, string $after): array
    {
        /** @var array<string, string> $replies */
        $replies = [];
        // Bez vlastní odpovědi v místnosti se do logu vůbec nejde: to je obvyklé dotazování.
        $sent = $this->log->settledAfter(MessageStatusChanged::class, function () use (&$replies, $roomId, $personId): array {
            /** @var array<string, string> $replies */
            $replies = self::query($roomId, $personId)->pluck('body', 'id')->all();

            return array_keys($replies);
        }, ['status' => OutboundStatus::Sent->value], $after, self::PAGE_SIZE);

        return array_map(fn (array $event): array => [
            'id' => $event['aggregate_id'],
            'text' => $replies[$event['aggregate_id']],
            'cursor' => $event['position'],
        ], $sent);
    }

    /** @return EloquentBuilder<RoomMessage> */
    private static function query(string $roomId, string $personId): EloquentBuilder
    {
        return RoomMessage::query()
            ->where('room_id', $roomId)->whereNull('origin_room_id')->where('channel', 'storefront')
            ->whereIn('status', OutboundStatus::reached())
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('room_messages as input')
                ->whereColumn('input.id', 'room_messages.reply_to_id')->where('input.room_id', $roomId)
                ->where('input.author_person_id', $personId)->where('input.direction', MessageDirection::Inbound->value)
                ->where('input.channel', 'storefront')->where('input.provider', 'storefront')->whereNull('input.origin_room_id'));
    }
}
