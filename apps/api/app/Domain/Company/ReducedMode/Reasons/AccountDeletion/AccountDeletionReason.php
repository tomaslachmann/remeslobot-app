<?php

namespace App\Domain\Company\ReducedMode\Reasons\AccountDeletion;

use App\Domain\Company\ReducedMode\ReducedModeReason;

/** Každý, kdo ve firmě je, má účet ke smazání (CONTEXT: Ochranná lhůta, #323). Přepíná {@see SwitchForAccountDeletion}. */
final class AccountDeletionReason implements ReducedModeReason
{
    public const string NAME = 'account_deletion';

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
        return false;
    }

    public function explanation(): string
    {
        return 'Účet je ke smazání.';
    }
}
