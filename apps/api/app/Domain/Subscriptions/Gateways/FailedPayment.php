<?php

namespace App\Domain\Subscriptions\Gateways;

use Carbon\CarbonImmutable;

/**
 * Neprošlá platba období, jak ji jádru předá adaptér poskytovatele ({@see PaymentGateway}, #320). Poskytovatel
 * může tutéž platbu zkusit vícekrát: každý neúspěšný pokus má stejné ID platby a vlastní okamžik.
 */
final readonly class FailedPayment
{
    public function __construct(
        public string $paymentId,
        public string $companyId,
        public string $subscriptionId,
        /** Okamžik neúspěšného pokusu, ne doručení webhooku. */
        public CarbonImmutable $failedAt,
    ) {}
}
