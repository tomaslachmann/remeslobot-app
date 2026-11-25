<?php

namespace App\Domain\Costs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Odpojení omylem doložené fotky od nákladu z věty; nese částku před odpojením i po něm (vrácená oprava). */
final class CostReceiptDetached implements EventType
{
    public function name(): string
    {
        return 'cost.receipt_detached';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'cost';
    }

    public function payload(): array
    {
        return [
            'file_id' => Field::id(),
            'previous_total' => Field::integer(),
            'previous_currency' => Field::code(),
            'total' => Field::integer(),
            'currency' => Field::code(),
        ];
    }
}
