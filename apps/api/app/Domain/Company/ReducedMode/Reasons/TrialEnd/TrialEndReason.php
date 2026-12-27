<?php

namespace App\Domain\Company\ReducedMode\Reasons\TrialEnd;

use App\Domain\Company\ReducedMode\ReducedModeReason;

/** Skončilo zkušební období bez předplatného (CONTEXT: Zkušební období). Nastavuje {@see EndTrial} (#316). */
final class TrialEndReason implements ReducedModeReason
{
    public const string NAME = 'trial_end';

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
        return 'Skončilo zkušební období.';
    }
}
