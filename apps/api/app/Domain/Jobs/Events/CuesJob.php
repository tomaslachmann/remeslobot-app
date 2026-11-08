<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Job;

/**
 * Nad změnou zakázky se parťák zamyslí u zakázky samé (#522, ADR 0044). Zakázka, která ve firmě
 * z kontextu není, podnět nemá. Třída s touto vlastností implementuje {@see Cueing};
 * `job.contact_removed` ji nemá, odpojení kontaktu k zamyšlení není.
 */
trait CuesJob
{
    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        return Job::query()->whereKey($event->aggregateId)->exists() ? CueSubject::job($event->aggregateId) : null;
    }
}
