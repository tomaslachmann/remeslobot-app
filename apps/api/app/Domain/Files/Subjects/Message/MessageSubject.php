<?php

namespace App\Domain\Files\Subjects\Message;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Files\Subjects\FileSubject;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

final class MessageSubject implements FileSubject
{
    public function name(): string
    {
        return 'message';
    }

    public function exists(string $id): bool
    {
        return AggregateLookup::exists(RoomMessage::class, $id);
    }

    public function jobId(string $id): ?string
    {
        $jobId = RoomMessage::query()->whereKey($id)->value('job_id');

        return is_string($jobId) ? $jobId : null;
    }

    public function customerId(string $id): ?string
    {
        return RoomCustomer::ofMessage($id);
    }
}
