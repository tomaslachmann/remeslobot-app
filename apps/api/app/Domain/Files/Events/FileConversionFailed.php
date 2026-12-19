<?php

namespace App\Domain\Files\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Obrázek nejde převést na JPEG pro PDF (#1961): poškozený obsah nebo vyčerpané pokusy. Originál zůstává. */
final class FileConversionFailed implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use LinksJobFromPayload;

    public function name(): string
    {
        return 'file.conversion_failed';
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
        return ['job_id' => Field::id()->nullable()];
    }
}
