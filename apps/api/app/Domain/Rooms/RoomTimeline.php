<?php

namespace App\Domain\Rooms;

use App\Domain\Rooms\Outbound\OutboundStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Čtení zpráv místnosti v jejím pořadí (`created_at`, `id`) pro tah parťáka (#29). Čte ve firmě
 * z `CompanyContext::run()`; místnost jiné firmy pod RLS neexistuje. Pozici v místnosti určuje
 * ID zprávy: „po zprávě“ znamená v pořadí místnosti za ní, nikdy čas porovnaný s hodinami.
 *
 * Pořadí stojí na tom, že zprávy místnosti zapisuje jen `RoomRecords` pod zámkem místnosti
 * (`TransactionLock`) až do commitu a `created_at` dává trigger z hodin databáze
 * (`clock_timestamp()`), ne PHP: zpráva commitnutá později má i pozdější `created_at`, i když
 * běží víc serverů aplikace, takže kurzor tahu (`after_input_id`) žádnou nepřeskočí. Kdo by
 * zprávy místnosti zapisoval mimo ten zámek, musí ho držet taky.
 */
final readonly class RoomTimeline
{
    /**
     * Příchozí zprávy z kanálů `$channels` po `$afterId` (bez něj od začátku) až po `$untilId`
     * včetně (bez něj do konce), od nejstarší; nejvýš `$limit` nejstarších z nich. Zbytek
     * zůstane za poslední vrácenou, takže ho vezme další čtení po ní a nic se nepřeskočí.
     *
     * @param  list<string>  $channels
     * @return list<RoomMessage>
     */
    public function inbound(string $roomId, array $channels, ?string $afterId, ?string $untilId = null, int $limit = 20): array
    {
        $query = $this->messages($roomId)->where('direction', MessageDirection::Inbound)->whereIn('channel', $channels);

        if ($afterId !== null) {
            $query->whereRaw('(created_at, id) > (select created_at, id from room_messages where id = ?)', [$afterId]);
        }
        if ($untilId !== null) {
            $query->whereRaw('(created_at, id) <= (select created_at, id from room_messages where id = ?)', [$untilId]);
        }

        return array_values($query->orderBy('created_at')->orderBy('id')->limit($limit)->get()->all());
    }

    /**
     * Posledních `$limit` zpráv obou směrů před zprávou `$beforeId`, od nejstarší.
     *
     * @return list<RoomMessage>
     */
    public function before(string $roomId, string $beforeId, int $limit): array
    {
        $query = $this->messages($roomId)
            ->whereRaw('(created_at, id) < (select created_at, id from room_messages where id = ?)', [$beforeId]);

        return array_reverse($this->newestFirst($query, $limit));
    }

    /**
     * Psal už parťák do místnosti tímto kanálem (před zprávou `$beforeId` v pořadí místnosti,
     * bez ní kdykoli)? První zpráva parťáka v kanálu musí říct, že je AI (ADR 0033). Zpráva,
     * která k zákazníkovi nedošla (vrácená, stažená, neodeslaná), se nepočítá: oznámení ponese
     * další zpráva.
     */
    public function assistantWrote(string $roomId, string $channel, ?string $beforeId = null): bool
    {
        $query = $this->messages($roomId)
            ->where('direction', MessageDirection::Outbound)
            ->where('author_kind', AuthorKind::Assistant)
            ->where('channel', $channel)
            ->whereNotIn('status', array_map(fn (OutboundStatus $status) => $status->value, OutboundStatus::dropped()));

        if ($beforeId !== null) {
            $query->whereRaw('(created_at, id) < (select created_at, id from room_messages where id = ?)', [$beforeId]);
        }

        return $query->exists();
    }

    /**
     * Kanál, kterým odpovědět: kanál příchozí zprávy `$messageId` této místnosti, bez ní kanál
     * poslední příchozí zprávy místnosti; `null`, když taková zpráva není.
     */
    public function replyChannel(string $roomId, ?string $messageId): ?string
    {
        $query = $messageId === null
            ? $this->messages($roomId)->where('direction', MessageDirection::Inbound)->orderByDesc('created_at')->orderByDesc('id')
            : $this->messages($roomId)->where('direction', MessageDirection::Inbound)->whereKey(Str::isUuid($messageId) ? $messageId : null);
        $channel = $query->value('channel');

        return is_string($channel) ? $channel : null;
    }

    /**
     * @return Builder<RoomMessage>
     */
    private function messages(string $roomId): Builder
    {
        return RoomMessage::query()->where('room_id', Str::isUuid($roomId) ? $roomId : null);
    }

    /**
     * @param  Builder<RoomMessage>  $query
     * @return list<RoomMessage>
     */
    private function newestFirst(Builder $query, int $limit): array
    {
        return array_values($query->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()->all());
    }
}
