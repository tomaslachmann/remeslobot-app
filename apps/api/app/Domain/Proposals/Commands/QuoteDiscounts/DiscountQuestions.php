<?php

namespace App\Domain\Proposals\Commands\QuoteDiscounts;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use Illuminate\Database\Eloquent\Builder;

/**
 * Otázky na slevu z jedné nabídky podle údajů v obsahu karty: téma sleva a tatáž nabídka. Otázka, u které model nabídku
 * neuvedl, sem patří taky; čí zákazník to je, ověří volající.
 */
final class DiscountQuestions
{
    /**
     * @param  Builder<Proposal>  $cards
     * @return Builder<Proposal>
     */
    public static function of(Builder $cards, string $quoteId): Builder
    {
        return $cards->where('payload->'.DecisionTopic::FIELD, DecisionTopic::DISCOUNT)
            ->where(fn (Builder $same) => $same->whereNull('payload->quote_id')->orWhere('payload->quote_id', $quoteId));
    }
}
