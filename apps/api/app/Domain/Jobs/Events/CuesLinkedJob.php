<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Job;

/**
 * Nad událostí jiného agregátu, která nese vazbu `job_id` (doklad #1518, nabídka #1533), se parťák zamyslí u té
 * zakázky (ADR 0044). Událost bez zakázky (`job_id` je `null`, třeba doklad jen na člověka) a zakázka, která ve firmě
 * z kontextu není, podnět nemají. Událost samé zakázky má {@see CuesJob}. Třída s touto vlastností implementuje
 * {@see Cueing} a její schéma nese `job_id`.
 */
trait CuesLinkedJob
{
    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        /** @var array{job_id: string|null} $payload schéma typu události */
        $payload = $event->payload;
        $jobId = $payload['job_id'];

        return $jobId !== null && Job::query()->whereKey($jobId)->exists() ? CueSubject::job($jobId) : null;
    }
}
