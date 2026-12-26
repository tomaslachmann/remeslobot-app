<?php

namespace App\Domain\Proposals\Types\Question\Contents\Handoff\Payment;

use App\Domain\Proposals\CustomerPaymentQuestions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionType;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Otázky na platbu, čekající nebo vyřízené (#1522): otázka s tématem `payment`. Je to předání, které Bára založí,
 * když zákazník mluví o úhradě nezaplacené faktury (karta se třemi volbami), i otázka vlastním textem s tímhle tématem
 * (`ask_tradesman`, `ask_for_decision`): připomínku drží každá. Jediná definice pro připomínku platby: co Bára smí nabídnout, co smí odejít po
 * schválení karty, co smí odejít z fronty a kterou odpověď Bára najde ve složce. Že jde o platbu, řekla Bára tématem
 * předání; co zákazník píše a co řemeslník odpověděl vlastními slovy, kód nečte (ADR 0041). Poznámka zákazníka pro
 * paměť sem nepatří a připomínky neovlivňuje. Čte ve firmě volajícího. Zbytek aplikace se ptá přes
 * {@see CustomerPaymentQuestions}.
 */
final class PaymentQuestions implements CustomerPaymentQuestions
{
    public function waitIn(string $roomId): bool
    {
        return $this->waitingIn($roomId)->exists();
    }

    public function waitingIn(string $roomId): Builder
    {
        return self::aboutPayment(RoomSubject::openIn($roomId));
    }

    /** `proposals.created_at` je na celé sekundy, proto se porovnává od začátku sekundy `$since`. */
    public function raisedSince(string $roomId, DateTimeInterface $since): bool
    {
        return self::aboutPayment(RoomSubject::in($roomId))->where('created_at', '>=', $since->format('Y-m-d H:i:sP'))->exists();
    }

    /** @return Builder<Proposal> */
    public function answeredIn(string $roomId): Builder
    {
        return self::aboutPayment(RoomSubject::in($roomId))->where('outcome', SettlementOutcome::Answered);
    }

    /** Volbu pozná podle textu, který jí dal kód ({@see PaymentChoices::PAID}). */
    public function lastConfirmedPaid(string $roomId, string $documentId): bool
    {
        $last = $this->answeredIn($roomId)->orderByDesc('answered_at')->orderByDesc('id')->first();
        $onCard = $last === null ? null : data_get($last->payload, self::FIELD.'.invoice.document_id');

        return ($last?->answer['option'] ?? null) === PaymentChoices::PAID && is_string($onCard) && Str::lower($onCard) === Str::lower($documentId);
    }

    /** Volbu pozná stejně jako {@see self::lastConfirmedPaid()}. */
    public function heldRemindersAt(string $documentId): ?CarbonImmutable
    {
        $last = self::aboutInvoice($documentId)->where('outcome', SettlementOutcome::Answered)->orderByDesc('answered_at')->orderByDesc('id')->first();

        return ($last?->answer['option'] ?? null) === PaymentChoices::HOLD ? $last->answered_at : null;
    }

    public function waitingOn(string $documentId): Builder
    {
        return self::aboutInvoice($documentId)->where('status', ProposalStatus::Pending);
    }

    /** @return Builder<Proposal> */
    private static function aboutInvoice(string $documentId): Builder
    {
        return self::aboutPayment(Proposal::query())->where('payload->'.self::FIELD.'->invoice->document_id', Str::lower($documentId));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $proposals
     * @return Builder<TModel>
     */
    private static function aboutPayment(Builder $proposals): Builder
    {
        return $proposals->where('type', QuestionType::NAME)->where('payload->'.DecisionTopic::FIELD, DecisionTopic::PAYMENT);
    }
}
