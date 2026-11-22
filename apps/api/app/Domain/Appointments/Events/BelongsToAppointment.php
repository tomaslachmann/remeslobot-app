<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Appointment;
use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomerRoom;

/**
 * Společné pro události termínu: druh agregátu a typovaná vazba `job_id` z payloadu, aby
 * termín byl na časové ose zakázky (ADR 0038, upřesnění #145), a komu se podnět váže. Třída
 * s touto vlastností implementuje {@see LinksAggregates} a {@see Cueing}.
 */
trait BelongsToAppointment
{
    public function aggregate(): string
    {
        return Appointment::AGGREGATE;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string|null>
     */
    public function links(string $aggregateId, array $payload): array
    {
        $jobId = $payload['job_id'] ?? null;

        return ['job_id' => is_string($jobId) ? $jobId : null];
    }

    /**
     * Nad termínem se parťák zamyslí u zákazníka zakázky: v jeho místnosti, a když ji zákazník
     * nemá, nad zakázkou. Zakázka, která ve firmě není, podnět nemá.
     */
    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        /** @var array{job_id: string} $payload schéma typu události */
        $payload = $event->payload;
        $jobId = $payload['job_id'];
        $room = JobCustomerRoom::of($jobId);

        if ($room !== null) {
            return CueSubject::room($room);
        }

        return Job::query()->whereKey($jobId)->exists() ? CueSubject::job($jobId) : null;
    }
}
