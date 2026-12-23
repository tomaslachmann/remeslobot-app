<?php

namespace App\Domain\Contacts\Access;

use App\Domain\Actions\Rejection;

/** Jediné odmítnutí akce, ke které člen přístup ke kontaktům telefonu nedal. */
final class ContactsAccessRequired
{
    public const string CODE = 'contacts_access_required';

    public static function rejection(): Rejection
    {
        return new Rejection(self::CODE, 'Přístup ke kontaktům není povolený.');
    }
}
