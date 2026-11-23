<?php

namespace App\Domain\Costs\Events;

use App\Domain\Costs\CostOrigin;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Firma má nový náklad (#504). Dodavatel je volný text a datum nákupu do logu nepatří, v payloadu
 * nejsou (ADR 0040); částky jsou v nejmenší jednotce měny, jak je přečetl model. Kód měny je
 * malými písmeny (`czk`), aby prošel tvarem stálého kódu.
 */
final class CostRecorded implements EventType
{
    public function name(): string
    {
        return 'cost.recorded';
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
            'origin' => Field::oneOf(...CostOrigin::cases()),
            'job_id' => Field::id()->nullable(),
            'file_id' => Field::id()->nullable(),
            'total' => Field::integer()->nullable(),
            'currency' => Field::code()->nullable(),
            'vat_amount' => Field::integer()->nullable(),
            'needs_clarification' => Field::boolean(),
        ];
    }
}
