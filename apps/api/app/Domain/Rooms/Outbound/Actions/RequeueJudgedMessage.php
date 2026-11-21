<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\RequestUntilGranted\RequestUntilGranted;
use App\Domain\Rooms\Outbound\Resend\ResendJudgments;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use Carbon\CarbonImmutable;

/**
 * Úsudek řekl „poslat“ (#199, cesta 1): zprávu, kterou řemeslník schválil „Poslat znovu?“ a nad kterou úsudek čeká
 * ({@see ResendJudgments}), zařadí jako nový pokus. Je to úkon, o kterém řemeslník už rozhodl, proto třída rizika
 * {@see RequestUntilGranted} (ADR 0041, upřesnění z #1083): parťák ho provede bez další karty.
 *
 * Nový pokus nemá okno na vrácení (ticket #199: „bez okna na vrácení“); tiché hodiny, zeď, strop, zákaz kontaktu
 * a režim „mluvím jen já“ hlídá převzetí jako u každé zprávy ({@see ClaimMessage}). Souhlas platí od okamžiku, kdy
 * úsudek viděl, co zákazník napsal (`$seenAt`, nejpozději teď na hodinách databáze): co zákazník napíše potom,
 * nový pokus při převzetí zastaví a řemeslník dostane „Poslat i tak?“ (#685).
 */
final readonly class RequeueJudgedMessage implements Action, ConcernsCustomer, RequestUntilGranted
{
    /** @param  string  $seenAt  okamžik (ISO 8601), ke kterému úsudek znal zprávy místnosti */
    public function __construct(public string $messageId, public string $seenAt) {}

    public function customerId(): ?string
    {
        return RoomCustomer::ofMessage($this->messageId);
    }

    public function handle(ActionContext $context): array
    {
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);
        $proposalId = app(ResendJudgments::class)->pendingProposal($message);
        if ($proposalId === null) {
            throw new Rejection(WithdrawJudgedMessage::NOT_PENDING, WithdrawJudgedMessage::NOT_PENDING_REASON);
        }
        if (! RequeueMessage::resendable($message, null)) {
            throw new Rejection('not_resendable', 'Znovu jde poslat jen zprávu, o které se neví, jestli došla.', ['status' => $message->status?->value]);
        }
        $now = app(RoomTimeline::class)->clock();
        $seen = CarbonImmutable::parse($this->seenAt);

        return [...RequeueMessage::newAttempt($context, $message, $now, null, $seen->lt($now) ? $seen : $now), 'proposal_id' => $proposalId];
    }
}
