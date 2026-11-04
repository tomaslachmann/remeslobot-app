<?php

namespace App\Domain\Subscriptions\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Vlastník zvolil období platby předplatného. Bez osobních údajů. */
final class BillingPeriodChosen implements EventType
{
    public function name(): string
    {
        return 'subscription.billing_period_chosen';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'subscription';
    }

    public function payload(): array
    {
        return ['billing_period' => Field::code(), 'version' => Field::integer()];
    }
}
