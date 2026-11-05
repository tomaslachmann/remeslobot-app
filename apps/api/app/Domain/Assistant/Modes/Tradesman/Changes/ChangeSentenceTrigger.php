<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes;

use App\Domain\Conversation\Events\EntryAdded;
use App\Domain\Conversation\Things\Things;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;

/**
 * Nová věc v rozhovoru ({@see Things}) požádá o přípravu věty o změnách předem (#461), aby ji
 * řemeslník při příštím otevření aplikace dostal hned. Job počká {@see self::DELAY} sekund: věci
 * jednoho tahu (blok, odpověď) se tak sejdou v jedné větě a co řemeslník mezitím uvidí na
 * obrazovce, už se nepočítá. Zprávy řemeslníka přípravu nespouštějí, nejsou to věci.
 */
final readonly class ChangeSentenceTrigger implements Consumer
{
    /** Za kolik sekund se věta připraví (moje rozhodnutí, #461). */
    public const int DELAY = 60;

    public function __construct(private Things $things) {}

    public function name(): string
    {
        return 'assistant.change_sentences';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(EntryAdded::class)) {
            return;
        }
        /** @var array{kind: string, user_id: string} $payload schéma typu události */
        $payload = $event->payload;

        if (in_array($payload['kind'], $this->things->kinds(), true)) {
            PrepareChangeSentence::request($event->companyId, $payload['user_id'], self::DELAY, ChangeSentencePreparation::BACKGROUND_LIMIT);
        }
    }
}
