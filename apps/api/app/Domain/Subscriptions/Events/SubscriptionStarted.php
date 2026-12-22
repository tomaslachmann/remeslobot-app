<?php

namespace App\Domain\Subscriptions\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Firma dostala předplatné: tarif, případný vylosovaný cenový bod a období platby. Bez osobních údajů. */
final class SubscriptionStarted implements EventType
{
    public function name(): string
    {
        return 'subscription.started';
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
        return ['plan' => Field::code(), 'price_point' => Field::integer()->nullable(), 'billing_period' => Field::code()];
    }
}
