<?php

namespace App\Domain\Notebook\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;
use App\Domain\Notebook\NotebookEntry;

/** Věc Zápisníku změnila stav: odškrtnutá, vrácená, nebo zrušená (#2203). Text věci do logu nepatří (ADR 0040). */
final class NotebookEntryStateChanged implements TellsConversation
{
    public function name(): string
    {
        return 'notebook.entry_state_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'notebook_entry';
    }

    public function payload(): array
    {
        return ['state' => Field::oneOf(...NotebookEntry::STATES), 'previous_state' => Field::oneOf(...NotebookEntry::STATES)];
    }

    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            $told[$event->id] = ['action' => 'notebook_entry_state_changed', 'entry_id' => $event->aggregateId, ...$event->payload];
        }

        return $told;
    }
}
