<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Zaplacené firmě skončilo zkušební období a vede se jako platící (#2496). Jen verze firmy (ADR 0040). */
final class PaidTrialEnded implements EventType
{
    public function name(): string
    {
        return 'company.paid_trial_ended';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'company';
    }

    public function payload(): array
    {
        return ['version' => Field::integer()];
    }
}
