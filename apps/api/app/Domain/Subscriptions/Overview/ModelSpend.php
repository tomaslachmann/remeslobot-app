<?php

namespace App\Domain\Subscriptions\Overview;

use App\Domain\SpendingCap\Cap\SpendingCapState;

/**
 * Útrata firmy za model v kalendářním měsíci firmy proti stropům útraty, v haléřích. Útrata je
 * předběžná (dnešek jde kurzem předchozího dne) a bez kurzu ČNB neznámá (`null`). Stav je verdikt
 * portu stropu útraty včetně úsporného režimu, ne porovnání částek tady.
 */
final readonly class ModelSpend
{
    public function __construct(
        public ?int $spent,
        public int $softCap,
        public int $hardCap,
        public SpendingCapState $state,
    ) {}
}
