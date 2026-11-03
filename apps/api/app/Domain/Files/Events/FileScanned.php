<?php

namespace App\Domain\Files\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Files\ScanStatus;

final class FileScanned implements EventType, LinksAggregates
{
    use LinksJobFromPayload;

    public function name(): string
    {
        return 'file.scanned';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'file';
    }

    public function payload(): array
    {
        return ['object_id' => Field::id(), 'result' => Field::oneOf(ScanStatus::Clean, ScanStatus::Infected, ScanStatus::Unverifiable), 'job_id' => Field::id()->nullable()];
    }
}
