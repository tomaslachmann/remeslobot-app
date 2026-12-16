<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Job;

/**
 * Nad tím, co se stalo s nabídkou (odeslání, přijetí, odmítnutí, stažení), se parťák zamyslí u její zakázky (#1533,
 * story #47, ADR 0044); nabídka zakázku má vždy. Co se stalo a kdo to udělal, ukáže složka (`quote_changes`), podnět
 * jen budí. Zakázka, která ve firmě z kontextu není, podnět nemá. Třída s touto vlastností implementuje {@see Cueing}.
 */
trait CuesQuoteJob
{
    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        /** @var array{job_id: string} $payload schéma typu události ({@see BelongsToQuote}) */
        $payload = $event->payload;

        return Job::query()->whereKey($payload['job_id'])->exists() ? CueSubject::job($payload['job_id']) : null;
    }
}
