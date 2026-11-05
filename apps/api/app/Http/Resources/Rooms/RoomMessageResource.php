<?php

namespace App\Http\Resources\Rooms;

use App\Domain\Rooms\Outbound\UndoDeadline;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * Zpráva v historii místnosti (CONTEXT: Zpráva), vždy s autorem a kanálem. `author_kind` říká,
 * za koho zpráva mluví (zákazník, parťák, řemeslník osobně); u zákazníka je v `author_person_id`,
 * `author_name`, `author_short_name` (od modelu, #458) a `author_identifier` člověk, který psal
 * (i kontaktní osoba), jinak jsou null. `job_id` je kapitola
 * zakázky, o které zpráva mluví, nebo null. `status` je stav odchozí zprávy (čeká, odešla, nedoručena,
 * stažena…), u příchozí null; historie podle něj řemeslníkovi pravdivě ukáže, co k zákazníkovi
 * nedošlo. `undo_until` je okamžik, do kdy jde čekající zprávu vrátit (konec okna na vrácení,
 * u zprávy držené tichými hodinami jejich konec); má ho jen zpráva ve stavu `queued` mailem
 * nebo SMS, jinak null. Autora (`author.identifiers`) načte volající najednou pro celou stránku.
 *
 * @property RoomMessage $resource
 */
final class RoomMessageResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, author_kind: 'customer'|'assistant'|'tradesman', author_person_id: string|null, author_name: string|null, author_short_name: string|null, author_identifier: string|null, channel: string, body: string, job_id: string|null, status: 'queued'|'undone'|'dispatching'|'sent'|'unknown'|'delivered'|'read'|'failed'|'withdrawn'|null, undo_until: string|null, created_at: string} */
    public function toArray(Request $request): array
    {
        $message = $this->resource;
        $undoUntil = app(UndoDeadline::class)->of($message);

        return [
            'id' => $message->id,
            'author_kind' => $message->author_kind->value,
            'author_person_id' => $message->author_person_id,
            'author_name' => $message->author?->display_name,
            'author_short_name' => $message->author?->short_name,
            'author_identifier' => $message->author?->shownIdentifier(),
            'channel' => $message->channel,
            'body' => $message->body,
            'job_id' => $message->job_id,
            'status' => $message->status?->value,
            'undo_until' => $undoUntil?->toIso8601ZuluString('microsecond'),
            'created_at' => $message->created_at?->toIso8601ZuluString('microsecond') ?? throw new LogicException('Zpráva nemá čas vzniku.'),
        ];
    }
}
