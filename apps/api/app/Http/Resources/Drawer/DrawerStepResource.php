<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Actions\Outcome;
use App\Domain\Drawer\Sections\StepLog\StepLogEntry;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Steps\StepChange;
use App\Domain\Steps\StepKind;
use App\Http\Resources\Rooms\RoomResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Krok parťáka v deníku (přihrádka Co udělala Bára, návrh 11h). Slova pro řemeslníka skládá
 * aplikace ze stálých hodnot: co krok byl (`kind`, `command`, šablona zprávy), čeho se týkal
 * (`customer`) a jak dopadl (`proposal.outcome`, `command_outcome`, `message.status`). Krok bez zprávy, návrhu
 * i příkazu pojmenuje podle `change` (zapnutí a zrušení zákazu kontaktu, #1038).
 * `customer` je člověk místnosti `room_id` ve tvaru `person` hlavičky místnosti; chybí u kroku bez
 * místnosti i u místnosti bez člověka (skryté číslo).
 *
 * @property StepLogEntry $resource
 */
final class DrawerStepResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, kind: StepKind, at: string, command: string|null, command_outcome: Outcome|null, change: StepChange|MissingValue, proposal: array{id: string, type: string, outcome: SettlementOutcome|null}|null, room_id: string|null, customer: array<string, mixed>|MissingValue, message: array{id: string, room_id: string, channel: string, template: string|null, status: OutboundStatus|null, status_reason: string|null, undo_until: string|null}|null} */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;
        $step = $entry->step;
        $proposal = $entry->proposal;
        $message = $entry->message;
        $outcome = $step->result['outcome'] ?? null;
        $change = $step->result['change'] ?? null;
        $change = is_string($change) ? StepChange::tryFrom($change) : null;

        return [
            'id' => $step->id,
            /** `did` (udělal), `proposed` (navrhl) nebo `discarded` (zahodil). */
            'kind' => $step->kind,
            /** Čas zápisu kroku v pásmu firmy (ISO 8601). */
            'at' => $entry->at->toIso8601String(),
            /** Odložený příkaz návrhu, který krok provedl nebo neprovedl (`customer_reply`…); `null` u kroku bez příkazu. */
            'command' => $step->deferred_command,
            /**
             * Jak dopadl příkaz kroku: `ok`, nebo proč neprošel (`rejected`, `rejected_hard_limit`…); takový krok je „zahodil“. `null` u kroku bez příkazu.
             *
             * @var Outcome|null
             */
            'command_outcome' => is_string($outcome) ? Outcome::tryFrom($outcome) : null,
            /**
             * Co krok změnil bez zprávy a návrhu (`contact_refused`, `contact_allowed`); chybí u kroku bez takové změny.
             *
             * @var StepChange
             *
             * @optional
             */
            'change' => $change ?? new MissingValue,
            /** Návrh, ze kterého krok vznikl: jeho druh a jak ho řemeslník vyřídil (`null` = čeká); `null` u kroku bez návrhu. */
            'proposal' => $proposal === null ? null : ['id' => $proposal->id, 'type' => $proposal->type, 'outcome' => $proposal->outcome],
            /** Aktuální místnost zákazníka, kterého se krok týká; `null`, když krok zákazníka nemá. */
            'room_id' => $entry->roomId,
            'customer' => $entry->customer === null ? new MissingValue : RoomResource::person($entry->customer),
            /**
             * Zpráva zákazníkovi, kterou krok nese, s aktuálním stavem. `undo_until` je okamžik, do
             * kdy ji jde vrátit (`POST …/rooms/{room}/messages/{message}/undo`, jako v místnosti);
             * `null`, když už odešla, odejít nemůže, nebo jde kanálem bez okna na vrácení. `null`
             * u kroku bez zprávy.
             */
            'message' => $message === null ? null : [
                'id' => $message->id,
                'room_id' => $message->room_id,
                'channel' => $message->channel,
                'template' => $message->template,
                'status' => $message->status,
                'status_reason' => $message->status_reason,
                'undo_until' => $entry->undoUntil?->toIso8601ZuluString('microsecond'),
            ],
        ];
    }
}
