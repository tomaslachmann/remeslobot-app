<?php

namespace App\Domain\Assistant\Fallbacks\NoCustomerReply;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;

/**
 * Režim odpověď modelu zákazníkovi nepředá (bez `reply_customer`, #104): tah je hotový, zákazník dostane šablonu předání a řemeslník předání.
 */
final readonly class NoCustomerReplyFallback extends FallbackModule
{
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

    /**
     * Tah, který řemeslníkovi položil konkrétní otázku (`ask_tradesman`), otázku předání
     * nepřidá (#345 S3 „otázka z nástroje nahrazuje předání“). Samotné tvrzení `handoff` tuhle zálohu
     * nepotřebuje: šablonu předání pošle z výsledku volání režim (#1069).
     *
     * TODO(#1070): v zákaznickém režimu dostane tah bez odpovědi nejdřív vynucené volání, záloha až po něm.
     */
    public function questionSuffices(): bool
    {
        return true;
    }
}
