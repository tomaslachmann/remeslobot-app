<?php

namespace App\Domain\Subscriptions\Overview;

use Carbon\CarbonImmutable;

/**
 * Řádek platby předplatného, jen se zapnutými platbami: cenový bod bez DPH, jak je uložený, a s DPH
 * k zobrazení (CONTEXT: Cenový bod), období platby a konec zkušebního období, dokud trvá.
 */
final readonly class PaymentTerms
{
    public function __construct(
        public int $pricePoint,
        public int $pricePointWithVat,
        public string $currency,
        public string $billingPeriod,
        public ?CarbonImmutable $trialEndsAt,
    ) {}
}
