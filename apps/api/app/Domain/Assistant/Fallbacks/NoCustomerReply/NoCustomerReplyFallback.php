<?php

namespace App\Domain\Assistant\Fallbacks\NoCustomerReply;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;

/**
 * Režim odpověď modelu zákazníkovi nepředá (bez `reply_customer`, #104): tah je hotový, zákazník dostane šablonu předání a řemeslník otázku.
 */
final readonly class NoCustomerReplyFallback implements TurnFallback
{
    public const string NAME = 'no_customer_reply';

    public function name(): string
    {
        return self::NAME;
    }

    public function reason(): FallbackReason
    {
        return FallbackReason::NoCustomerReply;
    }

    public function failed(): bool
    {
        return false;
    }

    public function tellsCustomer(): bool
    {
        return true;
    }
}
