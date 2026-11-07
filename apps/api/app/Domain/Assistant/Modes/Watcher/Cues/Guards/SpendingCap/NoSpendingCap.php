<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap;

final readonly class NoSpendingCap implements SpendingCap
{
    public function state(string $companyId): SpendingCapState
    {
        // TODO(#234): napojit skutečný stav stropu útraty firmy.
        return SpendingCapState::Below;
    }
}
