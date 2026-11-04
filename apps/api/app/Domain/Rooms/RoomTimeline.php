<?php

namespace App\Domain\Rooms;

use App\Domain\Rooms\Outbound\OutboundStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Čtení zpráv místnosti v jejím pořadí (`created_at`, `id`) pro tah parťáka (#29) a historii
 * v aplikaci (#183). Čte ve firmě z `CompanyContext::run()`; místnost jiné firmy pod RLS
 * neexistuje. Pozici v místnosti určuje ID zprávy: „po zprávě“ znamená v pořadí místnosti za
 * ní, nikdy čas porovnaný s hodinami.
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
     * Posledních `$limit` zpráv obou směrů před zprávou `$beforeId`, od nejstarší. Odchozí zpráva,
     * která k zákazníkovi nedošla a nedojde (vrácená, stažená, neodeslaná), v historii není;
     * čekající a nejistá nese svůj stav ({@see RoomMessage::$status}), ať ji model nebere jako
     * odeslanou.
     *
     * @return list<RoomMessage>
     */
    public function before(string $roomId, string $beforeId, int $limit): array
    {
        $query = $this->delivered($this->messages($roomId))
            ->whereRaw('(created_at, id) < (select created_at, id from room_messages where id = ?)', [$beforeId]);

        return array_reverse($this->newestFirst($query, $limit));
    }

    /**
     * Historie místnosti pro řemeslníka v aplikaci (#183): posledních `$limit` zpráv obou směrů
     * před zprávou `$beforeId` (bez ní do konce), od nejstarší; s `$jobId` jen zprávy té
     * kapitoly zakázky. Odchozí zpráva, která k zákazníkovi nedošla a nedojde, v historii není,
     * stejně jako u {@see self::before()}.
     *
     * @return list<RoomMessage>
     */
    public function history(string $roomId, ?string $jobId, ?string $beforeId, int $limit): array
    {
        $query = $this->delivered($this->messages($roomId));
        if ($jobId !== null) {
            $query->where('job_id', Str::isUuid($jobId) ? $jobId : null);
        }
        if ($beforeId !== null) {
            $query->whereRaw('(created_at, id) < (select created_at, id from room_messages where id = ?)', [Str::isUuid($beforeId) ? $beforeId : null]);
        }

        return array_reverse($this->newestFirst($query, $limit));
    }

    /**
     * Zakázky, o kterých se v místnosti mluvilo (kapitoly u zpráv), bez pořadí.
     *
     * @return list<string>
     */
    public function jobIds(string $roomId): array
    {
        return array_values(array_filter(
            $this->messages($roomId)->whereNotNull('job_id')->distinct()->pluck('job_id')->all(),
            'is_string',
        ));
    }

    /**
     * Došla už zákazníkovi do místnosti tímto kanálem nějaká zpráva parťáka? Rozhoduje se jen
     * podle zpráv, o kterých víme, že odešly ({@see OutboundStatus::reached()}): první zpráva
     * parťáka v kanálu musí říct, že je AI (ADR 0033), a zpráva, která se ještě může vrátit
     * nebo selhat, to za další zprávy neřekne.
     */
    public function assistantReached(string $roomId, string $channel): bool
    {
        return $this->messages($roomId)
            ->where('direction', MessageDirection::Outbound)
            ->where('author_kind', AuthorKind::Assistant)
            ->where('channel', $channel)
            ->whereIn('status', self::values(OutboundStatus::reached()))
            ->exists();
    }

    /**
     * Příchozí zpráva, na kterou odpovědět: `$messageId` této místnosti, bez ní poslední příchozí
     * zpráva místnosti; `null`, když taková zpráva není.
     */
    public function replyInput(string $roomId, ?string $messageId): ?RoomMessage
    {
        $query = $messageId === null
            ? $this->messages($roomId)->where('direction', MessageDirection::Inbound)->orderByDesc('created_at')->orderByDesc('id')
            : $this->messages($roomId)->where('direction', MessageDirection::Inbound)->whereKey(Str::isUuid($messageId) ? $messageId : null);

        return $query->first();
    }

    /**
     * Kanál, kterým odpovědět: kanál příchozí zprávy {@see self::replyInput()}.
     */
    public function replyChannel(string $roomId, ?string $messageId): ?string
    {
        return $this->replyInput($roomId, $messageId)?->channel;
    }

    /**
     * @param  list<OutboundStatus>  $statuses
     * @return list<string>
     */
    private static function values(array $statuses): array
    {
        return array_map(fn (OutboundStatus $status) => $status->value, $statuses);
    }

    /**
     * @return Builder<RoomMessage>
     */
    private function messages(string $roomId): Builder
    {
        return RoomMessage::query()->where('room_id', Str::isUuid($roomId) ? $roomId : null);
    }

    /**
     * Bez odchozích zpráv, které k zákazníkovi nedošly a nedojdou (vrácená, stažená, neodeslaná).
     *
     * @param  Builder<RoomMessage>  $query
     * @return Builder<RoomMessage>
     */
    private function delivered(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNull('status')->orWhereNotIn('status', self::values(OutboundStatus::dropped())));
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
