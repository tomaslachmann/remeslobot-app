<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap;

interface SpendingCap
{
    public function state(string $companyId): SpendingCapState;
}
