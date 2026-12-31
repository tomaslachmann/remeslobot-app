<?php

namespace App\Http\Resources\Rooms;

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\SendTime;
use App\Domain\Rooms\Outbound\UndoDeadline;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Time\SpokenTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;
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
 * nebo SMS, jinak null. `leaves` je, kdy čekající zpráva odejde, když čeká na dobu zpráv (`spoken` „v pondělí v 8:00“, #2550), jinak chybí. Autora (`author.identifiers`) načte volající najednou pro celou stránku.
 *
 * @property RoomMessage $resource
 */
final class RoomMessageResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, author_kind: 'customer'|'assistant'|'tradesman', author_person_id: string|null, author_name: string|null, author_short_name: string|null, author_identifier: string|null, channel: string, body: string, job_id: string|null, status: 'queued'|'undone'|'dispatching'|'sent'|'unknown'|'delivered'|'read'|'failed'|'withdrawn'|null, undo_until: string|null, leaves: array{at: string, spoken: string}|MissingValue, created_at: string} */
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
            'leaves' => self::leaves($message) ?? new MissingValue,
            'created_at' => $message->created_at?->toIso8601ZuluString('microsecond') ?? throw new LogicException('Zpráva nemá čas vzniku.'),
        ];
    }

    /** @return array{at: string, spoken: string}|null */
    private static function leaves(RoomMessage $message): ?array
    {
        if ($message->status !== OutboundStatus::Queued || $message->held_until === null || SendTime::tooLate($message->held_until, $message->valid_until)) {
            return null; // Zpráva držená do konce platnosti neodejde, stáhne se.
        }
        $now = app(RoomTimeline::class)->clock();
        if ($message->held_until <= $now) {
            return null;
        }
        $company = Company::current();

        return ['at' => $message->held_until->toIso8601ZuluString('microsecond'), 'spoken' => SpokenTime::soon($message->held_until, $now, $company->timezone, app(SendTime::class)->night($company, $now))];
    }
}
