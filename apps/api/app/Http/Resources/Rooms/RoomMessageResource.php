<?php

namespace App\Http\Resources\Rooms;

use App\Domain\Rooms\RoomMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * Zpráva v historii místnosti (CONTEXT: Zpráva), vždy s autorem a kanálem. `author_kind` říká,
 * za koho zpráva mluví (zákazník, parťák, řemeslník osobně); u zákazníka je v `author_person_id`
 * a `author_name` člověk, který psal (i kontaktní osoba), jinak jsou null. `job_id` je kapitola
 * zakázky, o které zpráva mluví, nebo null. `status` je stav odchozí zprávy (čeká, odešla, nedoručena,
 * stažena…), u příchozí null; historie podle něj řemeslníkovi pravdivě ukáže, co k zákazníkovi
 * nedošlo. Autora (`author`) načte volající najednou pro celou stránku.
 *
 * @property RoomMessage $resource
 */
final class RoomMessageResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, author_kind: 'customer'|'assistant'|'tradesman', author_person_id: string|null, author_name: string|null, channel: string, body: string, job_id: string|null, status: 'queued'|'undone'|'dispatching'|'sent'|'unknown'|'delivered'|'read'|'failed'|'withdrawn'|null, created_at: string} */
    public function toArray(Request $request): array
    {
        $message = $this->resource;

        return [
            'id' => $message->id,
            'author_kind' => $message->author_kind->value,
            'author_person_id' => $message->author_person_id,
            'author_name' => $message->author?->display_name,
            'channel' => $message->channel,
            'body' => $message->body,
            'job_id' => $message->job_id,
            'status' => $message->status?->value,
            'created_at' => $message->created_at?->toIso8601ZuluString('microsecond') ?? throw new LogicException('Zpráva nemá čas vzniku.'),
        ];
    }
}
