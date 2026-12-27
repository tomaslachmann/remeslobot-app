<?php

namespace App\Domain\Rooms;

use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Čtení zpráv místnosti v jejím pořadí (`created_at`, `id`) pro tah parťáka (#29) a historii
 * v aplikaci (#183). Čte ve firmě z `CompanyContext::run()`; místnost jiné firmy pod RLS
 * neexistuje. Pozici v místnosti určuje ID zprávy: „po zprávě“ znamená v pořadí místnosti za
 * ní, nikdy čas porovnaný s hodinami.
 *
 * Pořadí stojí na tom, že zprávy místnosti zapisuje jen `RoomRecords` pod zámkem místnosti
 * (`TransactionLock`) až do commitu a `created_at` dává trigger z hodin databáze ({@see self::clock()}),
 * ne PHP: zpráva commitnutá později má i pozdější `created_at`, i když běží víc serverů aplikace, takže
 * kurzor tahu (`after_input_id`) žádnou nepřeskočí. Přesunuté zprávy zůstávají v historii, ale nejsou
 * vstupem nových tahů. Kdo by zprávy místnosti zapisoval mimo ten zámek, musí ho držet taky.
 */
final readonly class RoomTimeline
{
    public function __construct(private MessageOrigins $origins) {}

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
        return $this->oldestInbound($this->inboundOf($roomId, $channels), $afterId, $untilId, $limit);
    }

    /**
     * Přišla do místnosti po okamžiku souhlasu `$since` příchozí zpráva z kanálů `$channels`? Hranice je
     * na hodinách databáze ({@see self::clock()}, {@see RequeueMessage::confirmedAt()}) jako `created_at`.
     *
     * @param  list<string>  $channels
     */
    public function inboundSince(string $roomId, array $channels, CarbonImmutable $since): bool
    {
        return $this->inboundOf($roomId, $channels)->where('created_at', '>', $since->format('Y-m-d H:i:s.uP'))->exists();
    }

    /** Teď na hodinách databáze (`app_clock()`) jako `created_at`: jediný zdroj času odchozích zpráv a rozhodnutí o návrzích (#756 A5). */
    public function clock(): CarbonImmutable
    {
        $now = DB::scalar('select app_clock()');

        return CarbonImmutable::parse(is_string($now) ? $now : throw new LogicException('Databáze nevrátila čas.'));
    }

    /**
     * Vstupy nového tahu bez přesunuté historie; při obnově zdrojového tahu jeho původní vstupy.
     *
     * @param  list<string>  $channels
     * @param  string|null  $runningOrigin  původní místnost obnovovaného tahu po přesměrování
     * @return list<RoomMessage>
     */
    public function turnInbound(string $roomId, array $channels, ?string $afterId, ?string $untilId = null, int $limit = 20, ?string $runningOrigin = null): array
    {
        $query = $this->inboundOf($roomId, $channels);
        $runningOrigin === null ? $query->where('excluded_from_turn', false) : $query->where('origin_room_id', $runningOrigin);

        return $this->oldestInbound($query, $afterId, $untilId, $limit);
    }

    /**
     * @param  list<string>  $channels
     * @return Builder<RoomMessage>
     */
    private function inboundOf(string $roomId, array $channels): Builder
    {
        return $this->messages($roomId)->where('direction', MessageDirection::Inbound)->whereIn('channel', $channels);
    }

    /**
     * @param  Builder<RoomMessage>  $query
     * @return list<RoomMessage>
     */
    private function oldestInbound(Builder $query, ?string $afterId, ?string $untilId, int $limit): array
    {
        if ($afterId !== null) {
            $query->whereRaw('(created_at, id) > (select created_at, id from room_messages where id = ?)', [$afterId]);
        }
        if ($untilId !== null) {
            $query->whereRaw('(created_at, id) <= (select created_at, id from room_messages where id = ?)', [$untilId]);
        }

        return array_values($query->orderBy('created_at')->orderBy('id')->limit($limit)->get()->all());
    }

    /**
     * Posledních `$limit` zpráv obou směrů před zprávou `$beforeId` (bez ní do konce), od nejstarší. Odchozí zpráva,
     * která k zákazníkovi nedošla a nedojde (vrácená, stažená, neodeslaná), v historii není;
     * čekající a nejistá nese svůj stav ({@see RoomMessage::$status}), ať ji model nebere jako
     * odeslanou.
     *
     * @return list<RoomMessage>
     */
    public function before(string $roomId, ?string $beforeId, int $limit): array
    {
        $query = $this->without($this->messages($roomId), OutboundStatus::dropped());
        if ($beforeId !== null) {
            $this->beforeMessage($query, $roomId, $beforeId);
        }

        return array_reverse($this->newestFirst($query, $limit));
    }

    /**
     * Historie místnosti pro řemeslníka v aplikaci (#183): posledních `$limit` zpráv obou směrů
     * před zprávou `$beforeId` (bez ní do konce), od nejstarší; s `$jobId` jen zprávy té
     * kapitoly zakázky. Kurzor i zakázku ověří volající ({@see self::contains()}, zakázky
     * místnosti). Na rozdíl od {@see self::before()} v ní je i nedoručená a stažená zpráva se svým stavem, ať řemeslník
     * vidí, co k zákazníkovi nedošlo; jen zprávu, kterou sám vrátil, ne.
     *
     * @return list<RoomMessage>
     */
    public function history(string $roomId, ?string $jobId, ?string $beforeId, int $limit): array
    {
        $query = $this->without($this->messages($roomId), OutboundStatus::retracted());
        if ($jobId !== null) {
            $this->chapters($query)->where('job_id', $jobId);
        }
        if ($beforeId !== null) {
            $this->beforeMessage($query, $roomId, $beforeId);
        }

        return array_reverse($this->newestFirst($query, $limit));
    }

    /**
     * Posledních `$limit` zpráv obou směrů od okamžiku `$since`, od nejstarší, ve všech stavech: složka myšlení (#225)
     * ukáže i vrácenou a staženou zprávu se stavem. S `$jobId` rozhovor od první zprávy, která tu zakázku nese, a jen když
     * tu taková je: všechny zprávy od ní dál, i ty bez zakázky nebo s jinou, protože odpověď zákazníka zakázku nenese a bez
     * ní by to vypadalo, že neodpověděl (#137, zakladatel 27. 12. 2026: „Ano, obě strany (Recommended)“).
     *
     * @return list<RoomMessage>
     */
    public function since(string $roomId, ?string $jobId, CarbonImmutable $since, int $limit): array
    {
        $query = $this->messages($roomId)->where('created_at', '>=', $since->format('Y-m-d H:i:s.uP'))
            ->when($jobId !== null, fn (Builder $all) => $all->whereRaw(
                '(created_at, id) >= (select created_at, id from room_messages where room_id = ? and job_id = ? order by created_at, id limit 1)',
                [$roomId, $jobId],
            ));

        return array_reverse($this->newestFirst($query, $limit));
    }

    /**
     * Počet zpráv viditelných v historii a příchozí zprávy po poslední doručené odpovědi. Odpověď
     * je zpráva s původem, který kryje zprávy zákazníka ({@see MessageOrigins::answering()}), a kryje
     * všechny starší zprávy, ať odpovídá na kteroukoli; připomínka (i schválená) ani šablona předání odpovědí není.
     *
     * @return array{moved_count: int, unanswered_ids: list<string>}
     */
    public function assignmentSummary(string $roomId): array
    {
        $count = $this->without($this->messages($roomId), OutboundStatus::retracted())->count();
        $reply = RoomMessage::withoutApprovedTemplates($this->messages($roomId))->where('direction', MessageDirection::Outbound)
            ->whereIn('status', self::values(OutboundStatus::reached()))
            ->whereIn('initiated_by', $this->origins->answering())
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        $unanswered = $this->messages($roomId)->where('direction', MessageDirection::Inbound)
            ->where('author_kind', AuthorKind::Customer);
        if ($reply !== null) {
            $unanswered->whereRaw('(created_at, id) > (select created_at, id from room_messages where id = ?)', [$reply->id]);
        }

        // TODO(#45): odpověď vyslovená v hovoru nemá odchozí řádek; zahrnout ji do shrnutí.
        $unansweredIds = $unanswered->orderBy('created_at')->orderBy('id')->pluck('id')->all();

        return ['moved_count' => $count, 'unanswered_ids' => array_values(array_filter($unansweredIds, 'is_string'))];
    }

    /** Je zpráva `$messageId` v místnosti `$roomId`? Kurzor odjinud historii neposouvá. */
    public function contains(string $roomId, string $messageId): bool
    {
        return $this->messages($roomId)->whereKey(Str::isUuid($messageId) ? $messageId : null)->exists();
    }

    /**
     * Zakázky, o kterých se v místnosti mluvilo (kapitoly u zpráv), bez pořadí.
     *
     * @return list<string>
     */
    public function jobIds(string $roomId): array
    {
        return array_values(array_filter(
            $this->chapters($this->messages($roomId))->distinct()->pluck('job_id')->all(),
            'is_string',
        ));
    }

    /**
     * Odešla už příjemci `$personId` do místnosti tímto kanálem nějaká zpráva parťáka ({@see OutboundStatus::reached()},
     * nebo `failed` z doručenky: poskytovatel ji přijal, má jeho ID; „Jen po odeslání“, zakladatel 15. 11. 2026, #1034)?
     * První zpráva parťáka v kanálu musí říct, že je AI (ADR 0033); vratná nebo při odeslání selhaná to za další neřekne. Bez příjemce (skryté číslo) platí celá místnost.
     */
    public function assistantReached(string $roomId, string $channel, ?string $personId): bool
    {
        return $this->assistantOutbound($roomId, $channel, $personId)->where(fn (Builder $q) => $q->whereIn('status', self::values(OutboundStatus::reached()))->orWhere(fn (Builder $f) => $f->where('status', OutboundStatus::Failed->value)->whereNotNull('provider_message_id')))->exists();
    }

    /** @return Builder<RoomMessage> */
    private function assistantOutbound(string $roomId, string $channel, ?string $personId): Builder
    {
        $messages = $this->messages($roomId)->where('direction', MessageDirection::Outbound)->where('author_kind', AuthorKind::Assistant)->where('channel', $channel);

        return $personId === null ? $messages : Addressee::addressedTo($messages, $personId);
    }

    /** Odesílá se právě příjemci `$personId` do místnosti tímto kanálem zpráva parťáka (`dispatching`)? */
    public function assistantDispatching(string $roomId, string $channel, ?string $personId): bool
    {
        return $this->assistantOutbound($roomId, $channel, $personId)->where('status', OutboundStatus::Dispatching->value)->exists();
    }

    /**
     * Příchozí zpráva, na kterou odpovědět: `$messageId` této místnosti, bez ní poslední, kterou napsal člověk místnosti, ne
     * kontaktní osoba (#137; {@see self::lastInbound()}). `null`, když taková zpráva není.
     */
    public function replyInput(string $roomId, ?string $messageId): ?RoomMessage
    {
        return $messageId === null
            ? $this->lastInbound($roomId, Room::query()->whereKey(Str::isUuid($roomId) ? $roomId : null)->first()?->person_id)
            : $this->messages($roomId)->where('direction', MessageDirection::Inbound)->whereKey(Str::isUuid($messageId) ? $messageId : null)->first();
    }

    /** Poslední příchozí zpráva místnosti od člověka `$personId` nebo bez autora; bez člověka od kohokoli kromě vymazaného (#1569), tomu odpovídá „Píšu sám“. */
    public function lastInbound(string $roomId, ?string $personId = null): ?RoomMessage
    {
        return $this->messages($roomId)->where('direction', MessageDirection::Inbound)->orderByDesc('created_at')->orderByDesc('id')
            ->when($personId !== null, fn (Builder $all) => $all->where(fn (Builder $own) => $own->whereNull('author_person_id')->orWhere('author_person_id', $personId)))
            ->when($personId === null, fn (Builder $all) => $all->whereDoesntHave('author', fn (Builder $author) => $author->whereNotNull('erased_at')))->first();
    }

    /** Kanál, kterým odpovědět: kanál příchozí zprávy {@see self::replyInput()}. */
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

    /** @return Builder<RoomMessage> */
    private function messages(string $roomId): Builder
    {
        return RoomMessage::query()->where('room_id', Str::isUuid($roomId) ? $roomId : null);
    }

    /**
     * Jen zprávy v kapitolách zakázek pro řemeslníka v aplikaci ({@see self::history()}, {@see self::jobIds()}).
     * Zpráva, kterou zahajuje Bára sama (`held_as_assistant`), nese zakázku kvůli dohodám ({@see CustomerStop::agreement()}),
     * do kapitoly nepatří: odpověď zákazníka zakázku nenese, takže by kapitola ukázala jen Bářinu stranu a vypadalo by to,
     * že zákazník neodpověděl. Složka zakázky v myšlení proto kapitolu nebere ({@see self::since()}).
     * TODO(#137): až zakázku ponesou i příchozí zprávy, nebo zakladatel rozhodne, co má filtr v aplikaci ukázat, podmínka zmizí.
     *
     * @param  Builder<RoomMessage>  $query
     * @return Builder<RoomMessage>
     */
    private function chapters(Builder $query): Builder
    {
        return $query->whereNotNull('job_id')->where('held_as_assistant', false);
    }

    /**
     * Bez odchozích zpráv ve stavech `$statuses`; příchozí zprávy stav nemají a zůstanou.
     *
     * @param  Builder<RoomMessage>  $query
     * @param  list<OutboundStatus>  $statuses
     * @return Builder<RoomMessage>
     */
    private function without(Builder $query, array $statuses): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNull('status')->orWhereNotIn('status', self::values($statuses)));
    }

    /**
     * Jen zprávy v pořadí místnosti před zprávou `$beforeId` téže místnosti.
     *
     * @param  Builder<RoomMessage>  $query
     * @return Builder<RoomMessage>
     */
    private function beforeMessage(Builder $query, string $roomId, string $beforeId): Builder
    {
        return $query->whereRaw(
            '(created_at, id) < (select created_at, id from room_messages where id = ? and room_id = ?)',
            [Str::isUuid($beforeId) ? $beforeId : null, Str::isUuid($roomId) ? $roomId : null],
        );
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
