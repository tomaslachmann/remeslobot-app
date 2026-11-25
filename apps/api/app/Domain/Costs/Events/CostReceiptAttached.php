<?php

namespace App\Domain\Costs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Doložení nákladu s přečtenými údaji a zachovanou zapsanou částkou. Bez volného textu a údajů dodavatele. */
final class CostReceiptAttached implements EventType
{
    public function name(): string
    {
        return 'cost.receipt_attached';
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
            'receipt_total' => Field::integer(),
            'receipt_currency' => Field::code(),
            'total' => Field::integer(),
            'currency' => Field::code(),
        ];
    }
}
