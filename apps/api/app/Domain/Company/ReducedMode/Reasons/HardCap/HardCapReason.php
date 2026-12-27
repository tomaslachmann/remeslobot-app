<?php

namespace App\Domain\Company\ReducedMode\Reasons\HardCap;

use App\Domain\Company\ReducedMode\ReducedModeReason;

/** Útrata firmy za model dosáhla tvrdého stropu za kalendářní měsíc (ADR 0042, #234). */
final class HardCapReason implements ReducedModeReason
{
    public const string NAME = 'hard_cap';

    public function name(): string
    {
        return self::NAME;
    }

    public function fromSubscription(): bool
    {
        return false;
    }

    public function fromSpending(): bool
    {
        return true;
    }

    public function explanation(): string
    {
        return 'Útrata za AI dosáhla tvrdého stropu. Začátkem dalšího měsíce se to samo vrátí.';
    }
}
