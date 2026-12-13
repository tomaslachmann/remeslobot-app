<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Job;

/**
 * Nad vystavením dokladu a nad platbou k němu se parťák zamyslí u zakázky dokladu (#1518, ADR 0044).
 * Doklad bez zakázky (jen člověk, {@see DocumentOwner}) a zakázka, která ve firmě z kontextu není,
 * podnět nemají. Třída s touto vlastností implementuje {@see Cueing}; platí pro každý typ dokladu,
 * dobropis nese zakázku opravované faktury.
 */
trait CuesDocumentJob
{
    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        /** @var array{job_id: string|null} $payload schéma typu události */
        $payload = $event->payload;
        $jobId = $payload['job_id'];

        return $jobId !== null && Job::query()->whereKey($jobId)->exists() ? CueSubject::job($jobId) : null;
    }
}
