<?php

namespace App\Domain\Company\ReducedMode\Reasons\PaymentFailed;

use App\Domain\Company\ReducedMode\ReducedModeReason;

/** Neprošla platba předplatného (rozhodnutí manažera 3. 11. 2026 v #234). Nastavuje #320. */
final class PaymentFailedReason implements ReducedModeReason
{
    public const string NAME = 'payment_failed';

    public function name(): string
    {
        return self::NAME;
    }

    public function fromSubscription(): bool
    {
        return true;
    }

    public function fromSpending(): bool
    {
        return false;
    }

    public function explanation(): string
    {
        return 'Neprošla platba předplatného.';
    }
}
