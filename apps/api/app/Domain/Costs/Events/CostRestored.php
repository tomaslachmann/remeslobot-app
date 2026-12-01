<?php

namespace App\Domain\Costs\Events;

use App\Domain\Costs\CostOrigin;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Obnovení zrušeného nákladu (#1544): náklad se vrátí do součtů a výpisů i s dokladem, který měl. Payload nese, o jaký náklad šlo (původ, zakázka, doklad,
 * částka); dodavatel, popis ani datum do logu nepatří (ADR 0040, jako {@see CostRecorded}).
 */
final class CostRestored implements EventType
{
    public function name(): string
    {
        return 'cost.restored';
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
        ];
    }
}
