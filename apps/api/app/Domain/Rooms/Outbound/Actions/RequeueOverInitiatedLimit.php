<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Proposals\Commands\SendOverInitiatedLimit\SendOverInitiatedLimitCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\Outbound\Limits\InitiatedLimit;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

/** Zařadí jediný schválený pokus po stropu. Odesílá až dispečer se zbývajícími kontrolami. */
final readonly class RequeueOverInitiatedLimit implements Action, ConcernsCustomer, ConfirmUntilGranted
{
    public function __construct(public string $messageId, public int $withdrawnAttempt, public string $proposalId) {}

    public function customerId(): ?string
    {
        return RoomCustomer::ofMessage($this->messageId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);
        $proposals = app(Proposals::class);
        $input = $proposals->approvedInput($this->proposalId, RoomSubject::NAME, $message->room_id, SendOverInitiatedLimitCommand::NAME, QuestionType::NAME);
        if ($input === null && $message->origin_room_id !== null) {
            $input = $proposals->approvedInput($this->proposalId, RoomSubject::NAME, $message->origin_room_id, SendOverInitiatedLimitCommand::NAME, QuestionType::NAME);
        }
        if (($input['message_id'] ?? null) !== $message->id || ($input['attempt'] ?? null) !== $this->withdrawnAttempt) {
            throw new Rejection('not_approved', 'Odeslání mimo strop vyžaduje výslovný souhlas k tomuto pokusu.');
        }
        if ($message->status !== OutboundStatus::Withdrawn || $message->status_reason !== InitiatedLimit::REASON || $message->attempt !== $this->withdrawnAttempt) {
            throw new Rejection('not_resendable', 'Zpráva už nečeká na toto rozhodnutí o stropu.');
        }

        // Původní čas ve frontě zůstává pro kontrolu stáří. Předchozí souhlas se stářím
        // nebo přeověřením se nepřenáší: řemeslník teď povolil pouze výjimku ze stropu.
        StatusChange::apply($context, $message, OutboundStatus::Queued, [
            'attempt' => $message->attempt + 1,
            'lookups' => 0,
            'status_reason' => null,
            'confirmed_at' => null,
            'initiated_limit_override' => true,
        ]);

        return ['message_id' => $message->id, 'attempt' => $message->attempt];
    }
}
