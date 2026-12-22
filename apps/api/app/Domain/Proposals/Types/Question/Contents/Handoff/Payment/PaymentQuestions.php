<?php

namespace App\Domain\Proposals\Types\Question\Contents\Handoff\Payment;

use App\Domain\Proposals\CustomerPaymentQuestions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionType;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Otázky na platbu, čekající nebo vyřízené (#1522): předání s tématem `payment`, které Bára založí, když zákazník
 * mluví o úhradě nezaplacené faktury. Jediná definice pro připomínku platby: co Bára smí nabídnout, co smí odejít po
 * schválení karty, co smí odejít z fronty a kterou odpověď Bára najde ve složce. Že jde o platbu, řekla Bára tématem
 * předání; co zákazník píše a co řemeslník odpověděl vlastními slovy, kód nečte (ADR 0041). Poznámka zákazníka pro
 * paměť sem nepatří a připomínky neovlivňuje. Čte ve firmě volajícího. Zbytek aplikace se ptá přes
 * {@see CustomerPaymentQuestions}.
 */
final class PaymentQuestions implements CustomerPaymentQuestions
{
    public function waitIn(string $roomId): bool
    {
        return self::aboutPayment(RoomSubject::openIn($roomId))->exists();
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

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $proposals
     * @return Builder<TModel>
     */
    private static function aboutPayment(Builder $proposals): Builder
    {
        return $proposals->where('type', QuestionType::NAME)->where('payload->kind', HandoffContent::NAME)
            ->where('payload->'.DecisionTopic::FIELD, DecisionTopic::PAYMENT);
    }
}
