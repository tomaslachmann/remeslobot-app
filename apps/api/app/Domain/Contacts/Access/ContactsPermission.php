<?php

namespace App\Domain\Contacts\Access;

/**
 * Povolil člen parťákovi přístup ke kontaktům svého telefonu? Odpovídá modul přístupů podle svého záznamu (#77),
 * kontakty vlastní záznam o povolení nemají: `contact_syncs.access` říká jen, kolik kontaktů telefon naposledy dal.
 */
interface ContactsPermission
{
    public function granted(string $userId): bool;
}
