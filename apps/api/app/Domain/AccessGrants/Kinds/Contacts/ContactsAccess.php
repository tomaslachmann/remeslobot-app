<?php

namespace App\Domain\AccessGrants\Kinds\Contacts;

use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\ForgetsData;
use App\Domain\AccessGrants\Kinds\GrantsOnCard;
use App\Domain\AccessGrants\Kinds\NotUsedYet;
use App\Domain\Actions\ActionContext;
use App\Domain\Contacts\Contacts;
use App\Support\Tenancy\UserContext;

/**
 * Kontakty telefonu: patří členovi, který je dal. Po odebrání zmizí otisky kontaktů z telefonu a vstupy dřívějších
 * kontaktových akcí, stejně jako synchronizace s `none` ({@see Contacts::forgetMember()}); ruční označení soukromých
 * čísel a odpovědi na otázky zůstávají a dál působí. Posun verze řekne telefonu, že má seznam poslat znovu celý, až
 * přístup zase dá.
 *
 * TODO(#238): telefon kontakty zatím nenačítá; až bude, odebrat {@see NotUsedYet}.
 * TODO(#1636): mobil po odebrání nesynchronizuje; server synchronizaci kontaktů (`SyncContacts`, #238) podle
 * přístupu nehlídá, takže telefon s oprávněním OS by hashe po odebrání nahrál znovu.
 */
final readonly class ContactsAccess implements AccessKind, ForgetsData, GrantsOnCard, NotUsedYet
{
    public const string NAME = 'contacts';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string NOTE = 'kontakty zatím nečteš';

    public function note(): string
    {
        return self::NOTE;
    }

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
