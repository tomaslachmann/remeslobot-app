<?php

namespace App\Domain\Conversation\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Do rozhovoru uživatele přibyl záznam. Na zprávu řemeslníka naváže tah parťáka v režimu
 * `tradesman` (#219). Obsah záznamu v payloadu není (ADR 0040), jen druh a odkazy.
 */
final class EntryAdded implements EventType
{
    public function name(): string
    {
        return 'conversation_entry.added';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'conversation_entry';
    }

    public function payload(): array
    {
        return [
            'kind' => Field::code(),
            'user_id' => Field::id(),
            'seq' => Field::integer(),
            'proposal_id' => Field::id()->nullable(),
            'step_id' => Field::id()->nullable(),
            'turn_id' => Field::id()->nullable(),
        ];
    }
}
