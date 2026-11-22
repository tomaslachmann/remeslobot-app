<?php

namespace App\Domain\Contacts;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Company\Membership;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\Events\ContactsChanged;
use App\Domain\People\Person;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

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
        // Doménová výjimka jako u ostatních modulů (CalendarRecords): HTTP z ní udělá 404.
        if (Membership::activeFor($userId) === null) {
            throw (new ModelNotFoundException)->setModel(Membership::class);
        }

        return $userId;
    }

    public function ownKey(): string
    {
        return bin2hex(app(ContactKeys::class)->forUser(self::memberId()));
    }

    /** @return array{access: 'all'|'limited'|'none', version: int} */
    public function ownState(): array
    {
        /** @var object{access: 'all'|'limited'|'none', version: int}|null $row */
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

    /**
     * Jediné místo, kde se posouvá verze synchronizace člena a hlásí změna. Opožděná dávka
     * se starou verzí pak dostane 409. Bez řádku synchronizace není co posouvat (`null`).
     */
    public static function bump(ActionContext $context, string $userId): ?int
    {
        /** @var object{id: string, version: int}|null $state */
        $state = self::state($userId)->first();
        if ($state === null) {
            return null;
        }
        $version = $state->version + 1;
        self::state($userId)->update(['version' => $version]);
        $context->record(ContactsChanged::class, $state->id, ['version' => $version]);

        return $version;
    }

    /**
     * Vyprázdní dřívější vstupy kontaktových akcí člena v `action_invocations` (firemní RLS,
     * ne uživatelská). Volá se po každé úspěšné synchronizaci, takže ve vstupu zůstane nejvýš
     * běžící dávka; ta jde dál idempotentně zopakovat.
     */
    public static function forgetSyncInputs(ActionContext $context, string $userId): void
    {
        InvocationInput::clearForActor($context, SyncContacts::class, $userId);
    }

    /**
     * Odebrání přístupu: zmizí všechno, co člen o svých kontaktech na server poslal. Vstupy
     * jeho dřívějších akcí vyprázdní `SyncContacts` sám na konci každé úspěšné dávky.
     */
    public static function forgetMember(string $userId): void
    {
        self::hashes($userId)->delete();
    }

    /**
     * Výmaz člověka u jednoho člena: hashe jeho telefonních čísel členovým klíčem a dřívější
     * vstupy. Klíč se odvodí jen u člena, který nějaké hashe drží.
     */
    public static function forgetPerson(ActionContext $context, string $userId, Person $person): void
    {
        /** @var list<string> $numbers */
        $numbers = $person->identifiers()->where('type', 'phone')->pluck('value_normalized')->all();
        if ($numbers !== [] && self::hashes($userId)->exists()) {
            $keys = app(ContactKeys::class);
            self::hashes($userId)->whereIn('hmac', array_map(fn (string $number) => $keys->hash($userId, $number), $numbers))->delete();
        }
        self::forgetSyncInputs($context, $userId);
    }
}
