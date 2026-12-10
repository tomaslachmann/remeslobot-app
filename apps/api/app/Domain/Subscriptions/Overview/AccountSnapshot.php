<?php

namespace App\Domain\Subscriptions\Overview;

use App\Domain\Company\CompanyMode;
use Carbon\CarbonImmutable;

/**
 * Přehled účtu firmy v jednom okamžiku ({@see AccountOverview}). Částky jsou v haléřích; minuty
 * a strop doplatku jsou měsíční (měsíc minut od `minutesMonthStart`, nezávislý na období platby).
 * Minuty měsíce zatím nic nepočítá (#321), proto jsou do té doby nulové.
 */
final readonly class AccountSnapshot
{
    public function __construct(
        public string $plan,
        public int $minutesUsed,
        public int $minutesIncluded,
        public CarbonImmutable $minutesMonthStart,
        public int $overageCap,
        public ModelSpend $spend,
        public CompanyMode $mode,
        public ?string $modeReason,
        public ?PaymentTerms $payment,
    ) {}
}
