<?php

namespace App\Domain\Documents\Story\Sources;

use App\Domain\Documents\Document;
use App\Domain\Documents\Story\StorySource;
use App\Domain\Documents\Story\StoryStep;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventType;

/**
 * Krok z události nad agregátem dokladu, jen první výskyt (vystaveno, PDF připraveno, otevřeno v portálu): zákazník
 * otevřel portál dvakrát je jeden krok „otevřel“ s prvním časem. Druh kroku je kód z konstruktoru, zdroj se podle něj
 * nevětví. Události plateb, které nesou doklad v payloadu, čte {@see PaymentEventSource}.
 */
final readonly class DocumentEventSource implements StorySource
{
    /** @param  class-string<EventType>  $event */
    public function __construct(private EventLog $log, private string $kind, private string $event) {}

    public function steps(Document $document): array
    {
        return array_map(fn ($event) => new StoryStep($this->kind, $event->occurredAt, $event->seq), $this->log->matching($this->event, aggregateId: $document->id, limit: 1));
    }
}
