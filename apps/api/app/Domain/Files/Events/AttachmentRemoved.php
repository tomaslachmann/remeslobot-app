<?php

namespace App\Domain\Files\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

final class AttachmentRemoved implements EventType, LinksAggregates
{
    use LinksJobFromPayload;

    public function name(): string
    {
        return 'attachment.removed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'attachment';
    }

    public function payload(): array
    {
        return ['message_id' => Field::id(), 'file_id' => Field::id(), 'job_id' => Field::id()->nullable()];
    }
}
