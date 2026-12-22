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
        /**
         * Stálé ID platby u poskytovatele, stejné ve všech událostech o téže platbě. ID události to není:
         * poskytovatel jich k jedné platbě posílá víc a každá by otevřela další období.
         */
        public string $paymentId,
        public string $companyId,
        public string $subscriptionId,
        /** Zaplacené období platby: jméno z registru období, které poskytovatel dostal při zahájení platby. */
        public string $billingPeriod,
        public int $amount,
        public string $currency,
        /** Okamžik platby, ne události: také stejný ve všech událostech o téže platbě. */
        public CarbonImmutable $paidAt,
    ) {}
}
