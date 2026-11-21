<?php

namespace App\Domain\Contacts;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Company\Membership;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Hranice kontaktů: žádný seznam hashů ani klíč kolegy nesmí do aplikace. */
final class Contacts
{
    public static function lock(): void
    {
        // Sync, odebrání přístupu a výmaz člověka mají stejné pořadí zápisů.
        TransactionLock::acquire('contacts', CompanyContext::active());
    }

    public static function memberId(): string
    {
        $userId = UserContext::active();
        if (Membership::activeFor($userId) === null) {
            throw new NotFoundHttpException;
        }

        return $userId;
    }

    public function ownKey(): string
    {
        return bin2hex(app(ContactKeys::class)->forUser(self::memberId()));
    }

    /** @return array{access: string, version: int} */
    public function ownState(): array
    {
        /** @var object{access: string, version: int}|null $row */
        $row = self::state(self::memberId())->first();

        return ['access' => $row->access ?? 'none', 'version' => $row->version ?? 0];
    }

    /** @internal Dotazy vždy pod firemní i uživatelskou RLS. */
    public static function hashes(string $userId): Builder
    {
        return DB::table('contact_hashes')->where('company_id', CompanyContext::active())->where('user_id', $userId);
    }

    /** @internal */
    public static function state(string $userId): Builder
    {
        return DB::table('contact_syncs')->where('company_id', CompanyContext::active())->where('user_id', $userId);
    }

    /** Plošně pro člena: historický delta batch může nést i už odebraný hash. */
    public static function forgetSyncInputs(ActionContext $context, string $userId): void
    {
        InvocationInput::clearForActor($context, SyncContacts::class, $userId);
    }
}
