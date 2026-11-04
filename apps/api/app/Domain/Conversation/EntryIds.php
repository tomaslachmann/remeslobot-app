<?php

namespace App\Domain\Conversation;

use Ramsey\Uuid\Uuid;

/**
 * ID záznamu rozhovoru odvozené z klíče idempotence (UUIDv5): kdo zapisuje bez telefonu (tah
 * parťáka, konzument události), dostane po opakování totéž ID, takže druhý záznam nevznikne.
 */
final class EntryIds
{
    /** Jmenný prostor odvozených ID záznamů (pevný, náhodně vygenerovaný jednou). */
    private const string NAMESPACE = '6f1c3c2e-6d0b-4f5e-9a57-2b8e9a1d4c71';

    public static function derived(string $key): string
    {
        return Uuid::uuid5(self::NAMESPACE, $key)->toString();
    }
}
