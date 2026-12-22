<?php

namespace App\Domain\Subscriptions\Gateways;

use Carbon\CarbonImmutable;

/**
 * Přijatá platba období, jak ji jádru předá adaptér poskytovatele ({@see PaymentGateway}), bez
 * tvaru jeho API. Firmu a předplatné poskytovatel vrací z odkazu, který dostal při zahájení
 * platby. Částka je v celých haléřích, jak ji poskytovatel strhl.
 */
final readonly class PeriodPayment
{
    public function __construct(
        /** ID události u poskytovatele: stejná událost doručená znovu má stejné ID. */
        public string $eventId,
        public string $companyId,
        public string $subscriptionId,
        /** Zaplacené období platby: jméno z registru období, které poskytovatel dostal při zahájení platby. */
        public string $billingPeriod,
        public int $amount,
        public string $currency,
        public CarbonImmutable $paidAt,
    ) {}
}
