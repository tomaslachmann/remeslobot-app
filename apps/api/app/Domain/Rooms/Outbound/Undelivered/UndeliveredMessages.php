<?php

namespace App\Domain\Rooms\Outbound\Undelivered;

use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Zpráva, která zákazníkovi nedošla (#1592, story #37 UC-6): poslední odchozí zpráva místnosti se stavem `failed`, po které
 * mu nic jiného neodešlo ani nečeká na odeslání, a ne starší než {@see self::DAYS} dní. Nedoručená, po které už zákazník
 * něco dostal, sem nepatří: to novější ji překrylo. Jediná definice pro složku Hlídače i kartu nového pokusu; kanál ani
 * důvod nerozlišuje (doručenky všech kanálů zapisuje `DeliveryReceipts`). Čte ve firmě z kontextu volajícího.
 */
final readonly class UndeliveredMessages
{
    /** Jak staré nedoručení ještě stojí za řeč; stejně daleko jako zprávy ve složce. */
    public const int DAYS = 14;

    public function __construct(private FirstContact $firstContact, private CustomerPersonas $personas) {}

    /**
     * Nedoručená zpráva v místnostech `$roomIds` (místnost a ty, které do ní řemeslník přiřadil) k okamžiku `$now`, nebo `null`.
     *
     * @param  list<string>  $roomIds
     */
    public function latest(array $roomIds, CarbonImmutable $now): ?RoomMessage
    {
        $outbound = fn (): Builder => RoomMessage::query()->whereIn('room_id', $roomIds)->where('direction', MessageDirection::Outbound);
        $failed = $outbound()->where('status', OutboundStatus::Failed)
            ->where('created_at', '>=', $now->subDays(self::DAYS)->utc()->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($failed === null) {
            return null;
        }
        $created = $failed->getRawOriginal('created_at');

        // Pořadí zpráv je (`created_at`, `id`) jako v `RoomTimeline`.
        return $outbound()->whereNotIn('status', self::values(OutboundStatus::dropped()))
            ->where(fn (Builder $later) => $later->where('created_at', '>', $created)
                ->orWhere(fn (Builder $same) => $same->where('created_at', $created)->where('id', '>', $failed->id)))
            ->exists() ? null : $failed;
    }

    /**
     * Text zprávy `$message` bez úvodu, který jí přidalo převzetí ({@see ClaimMessage}): oznámení AI, nebo pozdrav. Nový
     * pokus jiným kanálem dostane úvod znovu podle kanálu, kterým odejde. Úvod, který text nemá (persona se mezitím
     * přejmenovala), zůstane v textu: řemeslník ho vidí na kartě.
     */
    public function text(RoomMessage $message): string
    {
        foreach ($this->openings($message) as $opening) {
            if (str_starts_with($message->body, $opening.' ')) {
                return substr($message->body, strlen($opening) + 1);
            }
        }

        return $message->body;
    }

    /** @return list<string> */
    private function openings(RoomMessage $message): array
    {
        if ($message->ai_disclosure) {
            return [$this->firstContact->disclosure($message), AiDisclosure::text($this->personas->of($message->company_id))];
        }

        return $message->author_kind === AuthorKind::Assistant ? [AiDisclosure::GREETING.'.'] : [];
    }

    /**
     * @param  list<OutboundStatus>  $statuses
     * @return list<string>
     */
    private static function values(array $statuses): array
    {
        return array_map(fn (OutboundStatus $status) => $status->value, $statuses);
    }
}
