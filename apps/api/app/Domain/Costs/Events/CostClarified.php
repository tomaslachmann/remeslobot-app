<?php

namespace App\Domain\Costs\Events;

use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Nejasné údaje nákladu ({@see RecordCost::CLARIFIABLE}) doplnil řemeslník (#504). Payload nese stav po doplnění
 * jako {@see CostRecorded} a které údaje se doplnily (`fields`, jen kódy); dodavatel ani datum do logu nepatří (ADR 0040).
 */
final class CostClarified implements EventType
{
    public function name(): string
    {
        return 'cost.clarified';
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
            'job_id' => Field::id()->nullable(),
            'total' => Field::integer()->nullable(),
            'currency' => Field::code()->nullable(),
            'needs_clarification' => Field::boolean(),
            'fields' => Field::subsetOf(...RecordCost::CLARIFIABLE),
        ];
    }
}
