<?php

namespace App\Domain\Contacts\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Událost nenese hash, číslo ani odvozený klíč. */
final class ContactsChanged implements EventType
{
    public function name(): string
    {
        return 'contacts.changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'contact_sync';
    }

    public function payload(): array
    {
        return ['version' => Field::integer()];
    }
}
