<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Proposals\Commands\SendOverInitiatedLimit\SendOverInitiatedLimitCommand;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;
use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use App\Domain\Rooms\Outbound\MessageApproval;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\Outbound\UndoWindow;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;

/**
 * Zařadí jediný schválený pokus po stropu. Odesílá až dispečer se zbývajícími kontrolami, mail a SMS
 * po konci okna na vrácení ({@see UndoWindow}).
 */
final readonly class RequeueOverInitiatedLimit implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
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
        $input = MessageApproval::input($message, $this->proposalId, SendOverInitiatedLimitCommand::NAME, QuestionType::NAME);
        if (($input['message_id'] ?? null) !== $message->id || ($input['attempt'] ?? null) !== $this->withdrawnAttempt) {
            throw new Rejection('not_approved', 'Odeslání mimo strop vyžaduje výslovný souhlas k tomuto pokusu.');
        }
        if ($message->status !== OutboundStatus::Withdrawn || $message->status_reason !== InitiatedLimit::NAME || $message->attempt !== $this->withdrawnAttempt) {
            throw new Rejection('not_resendable', 'Zpráva už nečeká na toto rozhodnutí o stropu.');
        }

        // Nový pokus má okno na vrácení jako první zařazení (#752). Stáří se dál počítá od původního
        // okamžiku (`age_since`), nové okno ho nevynuluje. Dřívější „Poslat i tak“ (`confirmed_at`)
        // platí dál jako v `RequeueMessage`: řemeslník teď povolil výjimku ze stropu, nic neodvolal.
        $now = app(RoomTimeline::class)->clock();
        StatusChange::apply($context, $message, OutboundStatus::Queued, [
            'attempt' => $message->attempt + 1,
            'lookups' => 0,
            'dispatch_after' => app(UndoWindow::class)->endsAt($message->channel, $now),
            // Dřívější tiché hodiny už uplynuly (stažení stropem přichází až při převzetí); znovu je ověří převzetí.
            'held_until' => null,
            'age_since' => $message->ageSince(),
            'status_reason' => null,
            'limit_waiver' => InitiatedLimit::NAME,
            'act' => MessageActs::releasedByMember($message->act, RequeueMessage::confirmedSince($this->proposalId, $now)),
        ]);

        return ['message_id' => $message->id, 'attempt' => $message->attempt, ...DispatchMessage::times($message)];
    }
}
