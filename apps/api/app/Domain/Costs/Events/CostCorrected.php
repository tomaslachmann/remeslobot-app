<?php

namespace App\Domain\Costs\Events;

use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Řemeslník opravil už jistý údaj nákladu (#1545, #1462, {@see CorrectCost}). Payload nese kódy opravených údajů (`fields`)
 * a částku, měnu, datum a zakázku před opravou a po ní, aby šla oprava vrátit; popis je volný text a do logu nepatří
 * (ADR 0040), v `fields` je jen to, že se změnil.
 */
final class CostCorrected implements EventType
{
    public function name(): string
    {
        return 'cost.corrected';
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
            'fields' => Field::subsetOf(...CorrectCost::FIELDS),
            'previous_total' => Field::integer()->nullable(),
            'total' => Field::integer()->nullable(),
            'currency' => Field::code()->nullable(),
            'previous_purchased_on' => Field::date()->nullable(),
            'purchased_on' => Field::date()->nullable(),
            'previous_job_id' => Field::id()->nullable(),
            'job_id' => Field::id()->nullable(),
        ];
    }
}
