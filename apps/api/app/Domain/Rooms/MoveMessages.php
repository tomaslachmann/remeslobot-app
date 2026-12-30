<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\ActionContext;
use App\Domain\Rooms\Events\MessagePlaced;
use App\Domain\Rooms\Internal\RoomRecords;
use Illuminate\Support\Facades\DB;

/**
 * Přesun v transakci volající akce. Volající (přiřazení místnosti, sloučení lidí) drží před zámky místností sdílený
 * zámek nastavení odchozích zpráv: uvolnění zdržených zpráv ho drží výhradně před zámky více místností (#477).
 */
final class MoveMessages
{
    public static function between(ActionContext $context, Room $from, Room $to): void
    {
        RoomRecords::lockPair($context, $from, $to);
        // TODO(#669): ověřit přístup relace výlohy po přiřazení a zabránit úniku historie.
        RoomMessage::query()->where('room_id', $from->id)->update([
            'origin_room_id' => DB::raw('coalesce(origin_room_id, room_id)'),
            'room_id' => $to->id,
            'excluded_from_turn' => true,
        ]);
    }

    /**
     * Zprávy čekající v `$from` na výběr zakázky (#137) zařadí do `$to` (i do téže místnosti) jako vstup tahu. Obě místnosti
     * drží volající zamčené. Zpráva si nechá svůj čas; jen když je v `$to` mezitím novější, zařadí se těsně za ni, jinak by ji
     * kurzor tahu ({@see RoomTimeline::turnInbound()}) přeskočil.
     *
     * @return list<string> ID zařazených zpráv
     */
    public static function awaiting(ActionContext $context, Room $from, Room $to): array
    {
        $latest = RoomMessage::query()->where('room_id', $to->id)->where('awaits_job_choice', false)->orderByDesc('created_at')->orderByDesc('id')->first()?->created_at;
        $placed = [];
        foreach (RoomMessage::query()->where('room_id', $from->id)->where('awaits_job_choice', true)->orderBy('created_at')->orderBy('id')->get() as $message) {
            $latest = $latest === null || $message->created_at?->greaterThan($latest) === true ? $message->created_at : $latest->copy()->addMicrosecond();
            $message->update([
                'origin_room_id' => $message->origin_room_id ?? ($from->is($to) ? null : $from->id),
                'room_id' => $to->id,
                'created_at' => $latest,
                'awaits_job_choice' => false,
                'excluded_from_turn' => false,
            ]);
            $context->record(MessagePlaced::class, $message->id, ['room_id' => $to->id, 'channel' => $message->channel]);
            $placed[] = $message->id;
        }

        return $placed;
    }

    /**
     * Přesune zprávy z `$from` do `$to` a přesměruje `$from` na `$to` (přiřazení místnosti, sloučení lidí). Místnosti,
     * které vedly na `$from` (anonymní místnosti přiřazené sloučenému člověku, #1112), vedou rovnou na `$to`: řetěz
     * zůstane dlouhý jeden krok a vrácení jejich přiřazení najde zprávy tam, kde jsou.
     */
    public static function redirect(ActionContext $context, Room $from, Room $to): void
    {
        self::between($context, $from, $to);
        Room::query()->where('assigned_room_id', $from->id)->update(['assigned_room_id' => $to->id]);
        $from->update(['assigned_room_id' => $to->id, 'assigned_at' => app(RoomTimeline::class)->clock()->format('Y-m-d H:i:s.uP')]);
    }
}
