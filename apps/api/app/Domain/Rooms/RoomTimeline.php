<?php

namespace App\Domain\Rooms;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Čtení zpráv místnosti v jejím pořadí (`created_at`, `id`) pro tah parťáka (#29). Čte ve firmě
 * z `CompanyContext::run()`; místnost jiné firmy pod RLS neexistuje. Pozici v místnosti určuje
 * ID zprávy: „po zprávě“ znamená v pořadí místnosti za ní.
 */
final readonly class RoomTimeline
{
    /**
     * Příchozí zprávy z kanálů `$channels` po `$afterId` (bez něj od začátku) až po `$untilId`
     * včetně (bez něj do konce), od nejstarší; nejvýš `$limit` nejnovějších z nich.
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

        return array_reverse($this->newestFirst($query, $limit));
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
     * Psal už parťák do místnosti tímto kanálem před `$before`? První zpráva parťáka v kanálu
     * musí říct, že je AI (ADR 0033).
     */
    public function assistantWrote(string $roomId, string $channel, CarbonImmutable $before): bool
    {
        return $this->messages($roomId)
            ->where('direction', MessageDirection::Outbound)
            ->where('author_kind', AuthorKind::Assistant)
            ->where('channel', $channel)
            // Vazba s mikrosekundami a posunem: výchozí formát builderu by čas zaokrouhlil na sekundy.
            ->where('created_at', '<', $before->format('Y-m-d H:i:s.uP'))
            ->exists();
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
