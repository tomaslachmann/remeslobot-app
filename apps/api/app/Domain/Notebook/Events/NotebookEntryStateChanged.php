<?php

namespace App\Domain\Notebook\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;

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
        return ['state' => Field::code(), 'previous_state' => Field::code()];
    }

    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            $told[$event->id] = [
                'action' => 'notebook_entry_state_changed', 'entry_id' => $event->aggregateId,
                'previous_state' => $event->payload['previous_state'], 'state' => $event->payload['state'],
            ];
        }

        return $told;
    }
}
