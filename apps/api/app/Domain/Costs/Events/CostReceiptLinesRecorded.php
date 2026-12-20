<?php

namespace App\Domain\Costs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Položky účtenky přečtené pod nákladem (#1463): z které fotky a s jakými identifikátory položek. Náklad ani jeho součet se nemění. */
final class CostReceiptLinesRecorded implements EventType
{
    public function name(): string
    {
        return 'cost.receipt_lines_recorded';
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
            'line_ids' => Field::ids(),
        ];
    }
}
