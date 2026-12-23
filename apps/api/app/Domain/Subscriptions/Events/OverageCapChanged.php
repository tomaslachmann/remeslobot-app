<?php

namespace App\Domain\Subscriptions\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Řemeslník změnil měsíční strop doplatku nad minuty v ceně (#1637), v haléřích. Bez osobních údajů. */
final class OverageCapChanged implements EventType
{
    public function name(): string
    {
        return 'subscription.overage_cap_changed';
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
        return ['overage_cap' => Field::integer(), 'version' => Field::integer()];
    }
}
