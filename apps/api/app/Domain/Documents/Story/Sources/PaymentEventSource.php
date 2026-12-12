<?php

namespace App\Domain\Documents\Story\Sources;

use App\Domain\Documents\Document;
use App\Domain\Documents\Story\StorySource;
use App\Domain\Documents\Story\StoryStep;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventType;

/**
 * Krok z události platby, která nese doklad v payloadu (platba zapsána, platba stornována): každý výskyt je vlastní krok.
 * Částka v události není, v kroku také ne. Čte se přes částečný index `domain_events_payment_document`.
 */
final readonly class PaymentEventSource implements StorySource
{
    /** @param  class-string<EventType>  $event */
    public function __construct(private EventLog $log, private string $kind, private string $event) {}

    public function steps(Document $document): array
    {
        return array_map(fn ($event) => new StoryStep($this->kind, $event->occurredAt, $event->seq), $this->log->matching($this->event, ['document_id' => $document->id]));
    }
}
