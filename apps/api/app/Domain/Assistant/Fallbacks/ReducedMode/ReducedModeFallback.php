<?php

namespace App\Domain\Assistant\Fallbacks\ReducedMode;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Skips\ReducedMode\ReducedModeSkip;

/**
 * První tah zákazníka dne v úsporném režimu nebo nad tvrdým stropem útraty ({@see ReducedModeSkip}, #1121): model
 * se nevolá, zákazník dostane potvrzení příjmu místo šablony předání a řemeslník předání. Tah udělal, co v úsporném režimu
 * udělat má, proto skončí jako hotový.
 */
final readonly class ReducedModeFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::ReducedMode;
    }

    public function failed(): bool
    {
        return false;
    }

    public function tellsCustomer(): bool
    {
        return true;
    }

    public function customerTemplate(): string
    {
        return ReceiptConfirmationTemplate::NAME;
    }
}
