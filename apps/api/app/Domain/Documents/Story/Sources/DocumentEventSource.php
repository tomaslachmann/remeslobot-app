<?php

namespace App\Domain\Documents\Story\Sources;

use App\Domain\Documents\Document;
use App\Domain\Documents\Story\StorySource;
use App\Domain\Documents\Story\StoryStep;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventType;

/**
 * Krok z události logu, která patří dokladu. Dva tvary ({@see self::first()}, {@see self::each()}) dělají z událostí
 * kroky; druh kroku je kód z konstruktoru, zdroj se podle něj nevětví.
 */
final readonly class DocumentEventSource implements StorySource
{
    /** @param  class-string<EventType>  $event */
    private function __construct(private EventLog $log, private string $kind, private string $event, private bool $once) {}

    /**
     * Událost nad agregátem dokladu, jen první výskyt (vystaveno, PDF připraveno, otevřeno v portálu): zákazník
     * otevřel portál dvakrát je jeden krok „otevřel“ s prvním časem.
     *
     * @param  class-string<EventType>  $event
     */
    public static function first(EventLog $log, string $kind, string $event): self
    {
        return new self($log, $kind, $event, true);
    }

    /**
     * Události plateb, které nesou doklad v payloadu (platba zapsána, platba stornována): každý výskyt je vlastní krok.
     * Částka v události není, v kroku také ne.
     *
     * @param  class-string<EventType>  $event
     */
    public static function each(EventLog $log, string $kind, string $event): self
    {
        return new self($log, $kind, $event, false);
    }

    public function steps(Document $document): array
    {
        $events = $this->once
            ? array_slice($this->log->matching($this->event, aggregateId: $document->id), 0, 1)
            : $this->log->matching($this->event, ['document_id' => $document->id]);

        return array_map(fn ($event) => new StoryStep($this->kind, $event->occurredAt), $events);
    }
}
