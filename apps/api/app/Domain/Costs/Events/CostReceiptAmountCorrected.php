<?php

namespace App\Domain\Costs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Výslovná oprava částky v existujícím nákladu podle jeho doložené účtenky. */
final class CostReceiptAmountCorrected implements EventType
{
    public function name(): string
    {
        return 'cost.receipt_amount_corrected';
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
