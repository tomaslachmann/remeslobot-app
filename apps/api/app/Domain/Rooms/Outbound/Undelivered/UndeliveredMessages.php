<?php

namespace App\Domain\Rooms\Outbound\Undelivered;

use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Receipts\DeliveryReceipts;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Zprávy, které zákazníkovi nedošly (#1592, story #37 UC-6): odchozí zprávy místnosti se stavem `failed`, po kterých mu nic
 * jiného neodešlo ani nečeká na odeslání. Nedoručená, po které už zákazník něco dostal nebo dostane, sem nepatří: to novější
 * ji překrylo. Vrácená (`undone`) a stažená (`withdrawn`) zpráva nic nepřekryje, nedošla taky. Dvě nedoručené za sebou
 * (SMS i nový pokus e-mailem) jsou obě. Kanál ani důvod nerozlišuje: doručenky všech kanálů zapisuje {@see DeliveryReceipts}.
 * Čte ve firmě z kontextu volajícího.
 */
final readonly class UndeliveredMessages
{
    /**
     * Nedoručené zprávy v místnostech `$roomIds` (místnost a ty, které do ní řemeslník přiřadil) vzniklé od `$since`, nejvýš
     * `$limit` posledních, od nejstarší. Pořadí zpráv je (`created_at`, `id`) jako v `RoomTimeline`.
     *
     * @param  list<string>  $roomIds
     * @return list<RoomMessage>
     */
    public function since(array $roomIds, CarbonImmutable $since, int $limit): array
    {
        $outbound = fn (): Builder => RoomMessage::query()->whereIn('room_id', $roomIds)->where('direction', MessageDirection::Outbound);
        $last = $outbound()->whereNotIn('status', array_map(fn (OutboundStatus $status): string => $status->value, OutboundStatus::dropped()))
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        $failed = $outbound()->where('status', OutboundStatus::Failed)
            ->where('created_at', '>=', $since->utc()->format('Y-m-d H:i:s.uP'))
            ->when($last !== null, fn (Builder $query) => $query->where(fn (Builder $later) => $later
                ->where('created_at', '>', $last?->getRawOriginal('created_at'))
                ->orWhere(fn (Builder $same) => $same->where('created_at', $last?->getRawOriginal('created_at'))->where('id', '>', $last?->id))))
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()->all();

        return array_values(array_reverse($failed));
    }

    /**
     * Šla už zpráva `$message` s textem `$text` (bez oznámení AI) jinudy, nebo je sama tím opakováním (#1592: tatáž zpráva
     * jinudy nejvýš jednou)? Jiná zpráva Báry v místnostech `$roomIds`, jejíž tělo končí tímtéž textem (začátek může být
     * oznámení AI, které jí přidalo převzetí), v jakémkoli stavu. Porovnává se celý text, ne jazyk.
     *
     * @param  list<string>  $roomIds
     */
    public function resent(RoomMessage $message, array $roomIds, string $text): bool
    {
        return RoomMessage::query()->whereIn('room_id', $roomIds)->where('direction', MessageDirection::Outbound)
            ->where('author_kind', AuthorKind::Assistant)->whereKeyNot($message->id)
            ->whereRaw('right(body, char_length(?)) = ?', [$text, $text])->exists();
    }
}
