<?php

namespace App\Domain\Rooms\Channels\Storefront;

use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class StorefrontReplies
{
    public function __construct(private StorefrontMessages $messages) {}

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
                'messages' => $room === null ? [] : self::replies($room->id, $personId, $after),
            ];
        });
    }

    /** @return list<array{id: string, text: string, cursor: string}> */
    private static function replies(string $roomId, string $personId, string $after): array
    {
        [$tx, $seq] = explode(':', $after, 2);
        // Pod hranicí snapshotu nemůže později přibýt starší commit (stejně jako u konzumentů logu).
        $rows = DB::table('domain_events as event')
            ->join('room_messages as reply', 'reply.id', '=', 'event.aggregate_id')
            ->where('event.type', (new MessageStatusChanged)->name())
            ->where('event.payload->status', OutboundStatus::Sent->value)
            ->where('event.payload->room_id', $roomId)
            ->whereRaw('(event.tx_id, event.seq) > (?::xid8, ?::bigint)', [$tx, $seq])
            ->whereRaw('event.tx_id < pg_snapshot_xmin(pg_current_snapshot())')
            ->where('reply.room_id', $roomId)
            ->whereNull('reply.origin_room_id')
            ->where('reply.channel', 'storefront')
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('room_messages as input')
                ->whereColumn('input.id', 'reply.reply_to_id')->where('input.room_id', $roomId)
                ->where('input.author_person_id', $personId)->where('input.direction', MessageDirection::Inbound->value)
                ->where('input.channel', 'storefront')->where('input.provider', 'storefront')->whereNull('input.origin_room_id'))
            ->orderBy('event.tx_id')->orderBy('event.seq')->limit(50)
            ->get(['reply.id', 'reply.body as text', DB::raw("event.tx_id::text || ':' || event.seq::text as cursor")]);

        /** @var list<array{id: string, text: string, cursor: string}> $messages */
        $messages = array_values($rows->map(fn (\stdClass $row) => (array) $row)->all());

        return $messages;
    }
}
