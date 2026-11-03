<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Str;

/**
 * Zprávu ve stavu `unknown` zařadí znovu jako nový pokus: jen po souhlasu řemeslníka
 * (odložený příkaz `resend_message`, rozhodnutí zakladatele 3. 11. 2026, bod 5), nikdy sama.
 * Nový pokus má vlastní referenci u poskytovatele. Moje rozhodnutí (implementace): okno na
 * vrácení už nemá (řemeslník právě řekl „pošli“), tiché hodiny a přeověření zahajované zprávy
 * platí dál.
 *
 * Akci smí provést jen odložený příkaz schváleného návrhu „Poslat znovu?“ k této zprávě
 * (ověří ho sama, `not_approved`).
 */
final readonly class RequeueMessage implements Action
{
    /**
     * @param  string  $proposalId  schválený návrh „Poslat znovu?“ právě k této zprávě
     */
    public function __construct(public string $messageId, public string $proposalId) {}

    public function handle(ActionContext $context): array
    {
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);

        if (! $this->approved($message)) {
            throw new Rejection('not_approved', 'Znovu jde poslat jen zprávu, kterou řemeslník schválil návrhem „Poslat znovu?“.');
        }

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

    /** Obrana do hloubky: schválený návrh místnosti zprávy, který žádá právě tuto zprávu. */
    private function approved(RoomMessage $message): bool
    {
        $proposal = Str::isUuid($this->proposalId) ? Proposal::query()->whereKey($this->proposalId)->first() : null;

        $command = $proposal?->payload['command'] ?? null;

        return $proposal !== null && is_array($command)
            && $proposal->type === ApprovalType::NAME
            && $proposal->subject_type === RoomSubject::NAME && $proposal->subject_id === $message->room_id
            && $proposal->status === ProposalStatus::Answered
            && ($proposal->answer['decision'] ?? null) === ApprovalType::APPROVE
            && ($command['type'] ?? null) === ResendMessageCommand::NAME
            && is_array($command['input'] ?? null) && ($command['input']['message_id'] ?? null) === $message->id;
    }
}
