<?php

namespace App\Domain\AccessGrants\Kinds\Contacts;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\ForgetsData;
use App\Domain\AccessGrants\Kinds\GrantsOnCard;
use App\Domain\Actions\ActionContext;
use App\Domain\Contacts\Access\ContactsPermission;
use App\Domain\Contacts\Contacts;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Kontakty telefonu: patří členovi, který je dal. Po odebrání zmizí otisky kontaktů z telefonu a vstupy dřívějších
 * kontaktových akcí, stejně jako synchronizace s `none` ({@see Contacts::forgetMember()}); ruční označení soukromých
 * čísel a odpovědi na otázky zůstávají a dál působí. Posun verze řekne telefonu, že má seznam poslat znovu celý, až
 * přístup zase dá.
 *
 * Telefon kontakty synchronizuje jen s uděleným přístupem (#238): přečte verzi, pak si přístup ověří a dávku pošle s tou
 * verzí. Odebrání verzi vždy posune (i před první synchronizací), takže rozběhnutá dávka dostane 409 a otisky nenahraje.
 * Klienta, který si přístup neověří, odmítne `SyncContacts` sám podle {@see self::granted()} (#1636).
 */
final readonly class ContactsAccess implements AccessKind, ContactsPermission, ForgetsData, GrantsOnCard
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

    public function granted(string $userId): bool
    {
        return AccessGrants::state(self::NAME, $this->holder($userId))['state'] === AccessGrants::GRANTED;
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
            // Bez řádku by verze zůstala 0 a rozběhnutá první synchronizace by po odebrání prošla.
            DB::table('contact_syncs')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'company_id' => $context->companyId(), 'user_id' => $holder,
                'access' => 'none', 'version' => 0, 'synced_at' => now(),
            ]);
            Contacts::state($holder)->update(['access' => 'none', 'synced_at' => now()]);
            Contacts::forgetSyncInputs($context, $holder);
            Contacts::bump($context, $holder);
        });
    }
}
