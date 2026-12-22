<?php

namespace App\Domain\AccessGrants\Kinds\Contacts;

use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\ForgetsData;
use App\Domain\AccessGrants\Kinds\GrantsOnCard;
use App\Domain\Actions\ActionContext;
use App\Domain\Contacts\Contacts;
use App\Support\Tenancy\UserContext;

/**
 * Kontakty telefonu: patří členovi, který je dal. Po odebrání zmizí otisky kontaktů z telefonu a vstupy dřívějších
 * kontaktových akcí, stejně jako synchronizace s `none` ({@see Contacts::forgetMember()}); ruční označení soukromých
 * čísel a odpovědi na otázky zůstávají a dál působí. Posun verze řekne telefonu, že má seznam poslat znovu celý, až
 * přístup zase dá.
 *
 * Telefon kontakty synchronizuje jen s uděleným přístupem a před každým pokusem si ho na serveru ověří (#238).
 * TODO(#1636): server synchronizaci kontaktů (`SyncContacts`) podle přístupu nehlídá, takže odebrání souběžné s rozběhnutou
 * dávkou může otisky nahrát znovu.
 */
final readonly class ContactsAccess implements AccessKind, ForgetsData, GrantsOnCard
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
        // Data kontaktů jsou pod uživatelskou RLS držitele: odebrání kartou nebo poradou neběží v jeho kontextu.
        UserContext::run($holder, function () use ($context, $holder): void {
            Contacts::forgetMember($holder);
            Contacts::state($holder)->update(['access' => 'none', 'synced_at' => now()]);
            Contacts::forgetSyncInputs($context, $holder);
            Contacts::bump($context, $holder);
        });
    }
}
