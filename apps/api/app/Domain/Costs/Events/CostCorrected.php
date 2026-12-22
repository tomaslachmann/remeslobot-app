<?php

namespace App\Domain\Costs\Events;

use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Řemeslník opravil už jistý údaj nákladu (#1545, #1462, {@see CorrectCost}). Payload nese kódy opravených údajů (`fields`)
 * a částku, měnu a zakázku před opravou a po ní, aby šla oprava vrátit; popis ani datum do logu nepatří (ADR 0040,
 * jako u {@see CostClarified}), v `fields` je jen to, že se změnily. `cost_only` je volba „jen náklad“ po opravě (#1466);
 * je-li ve `fields`, před opravou byla opačná. `no_receipt` stejně pro „doklad nemám“ (#1550);
 * verze 1 ho nemá.
 */
final class CostCorrected implements EventType
{
    public function name(): string
    {
        return 'cost.corrected';
    }

    public function version(): int
    {
        return 2;
    }

    public function aggregate(): string
    {
        return 'cost';
    }

    public function payload(): array
    {
        return [
            'fields' => Field::subsetOf(...CorrectCost::FIELDS),
            'previous_total' => Field::integer()->nullable(),
            'total' => Field::integer()->nullable(),
            'currency' => Field::code()->nullable(),
            'previous_job_id' => Field::id()->nullable(),
            'job_id' => Field::id()->nullable(),
            'cost_only' => Field::boolean(),
            'no_receipt' => Field::boolean(),
        ];
    }
}
