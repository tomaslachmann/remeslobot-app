<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\RoomMessage;

/**
 * Zprávu ve stavu `unknown` zařadí znovu jako nový pokus: jen po souhlasu řemeslníka
 * (odložený příkaz `resend_message`, rozhodnutí zakladatele 3. 11. 2026, bod 5), nikdy sama.
 * Nový pokus má vlastní referenci u poskytovatele. Moje rozhodnutí (implementace): okno na
 * vrácení už nemá (řemeslník právě řekl „pošli“), tiché hodiny a přeověření zahajované zprávy
 * platí dál.
 */
final readonly class RequeueMessage implements Action
{
    public function __construct(public string $messageId) {}

    public function handle(ActionContext $context): array
    {
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);

        if ($message->status !== OutboundStatus::Unknown) {
            throw new Rejection('not_unknown', 'Znovu jde poslat jen zprávu, o které se neví, jestli došla.', ['status' => $message->status?->value]);
        }
        StatusChange::apply($context, $message, OutboundStatus::Queued, [
            'attempt' => $message->attempt + 1,
            'lookups' => 0,
            'dispatch_after' => now(),
            'held_until' => null,
        ]);

        return ['message_id' => $message->id, 'attempt' => $message->attempt];
    }
}
