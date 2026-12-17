<?php

namespace App\Domain\AccessGrants\Kinds\Contacts;

use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\Actions\ActionContext;
use App\Domain\Contacts\Contacts;

/**
 * Kontakty telefonu: patří členovi, který je dal. Po odebrání zmizí všechno, co člen o kontaktech poslal
 * (hashe, soukromá označení, otázky, vstupy dřívějších synchronizací), stejně jako synchronizace s `none`;
 * posun verze řekne telefonu, že má seznam poslat znovu celý, až přístup zase dá.
 */
final readonly class ContactsAccess implements AccessKind
{
    public const string NAME = 'contacts';

    public function name(): string
    {
        return self::NAME;
    }

    public function holder(string $userId): string
    {
        return $userId;
    }

    public function forget(ActionContext $context, ?string $holder): void
    {
        if ($holder === null) {
            return;
        }
        Contacts::lock();
        Contacts::forgetMember($holder);
        Contacts::state($holder)->update(['access' => 'none', 'synced_at' => now()]);
        Contacts::forgetSyncInputs($context, $holder);
        Contacts::bump($context, $holder);
    }
}
