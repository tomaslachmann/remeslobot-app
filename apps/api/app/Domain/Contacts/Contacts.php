<?php

namespace App\Domain\Contacts;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Membership;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\Events\ContactsChanged;
use App\Domain\People\Person;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Hranice kontaktů: žádný seznam hashů ani klíč kolegy nesmí do aplikace. */
final class Contacts
{
    public const string ACCESS_REQUIRED = 'contacts_access_required';

    /** Jediné odmítnutí akce, ke které člen přístup ke kontaktům nedal. */
    public static function accessRequired(): Rejection
    {
        return new Rejection(self::ACCESS_REQUIRED, 'Přístup ke kontaktům není povolený.');
    }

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

    /**
     * Členové firmy, u kterých můžou být data kontaktů, seřazení podle ID. Každá synchronizace má složený FK na
     * členství (i čekající), takže stačí projít členství; data kontaktů jsou pod RLS člena a jinak je nenajdeme.
     *
     * @return list<string>
     */
    public static function memberIds(): array
    {
        /** @var list<string> $users */
        $users = Membership::query()->orderBy('user_id')->pluck('user_id')->unique()->values()->all();

        return $users;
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

    /** @internal Výslovná soukromá označení člena (#236 B). */
    public static function privacy(string $userId): Builder
    {
        return DB::table('contact_privacy')->where('company_id', CompanyContext::active())->where('user_id', $userId);
    }

    /** @internal Výslovně označí číslo člena jako soukromé; `false`, když už označené bylo. */
    public static function markPrivate(string $userId, string $hmac): bool
    {
        return DB::table('contact_privacy')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'company_id' => CompanyContext::active(), 'user_id' => $userId, 'hmac' => $hmac,
        ]) > 0;
    }

    /** @internal Jednorázové otázky člena u soukromého zákazníka. */
    public static function questions(string $userId): Builder
    {
        return DB::table('contact_questions')->where('company_id', CompanyContext::active())->where('user_id', $userId);
    }

    /** @internal Zprávy z čísel, u kterých se Bára řemeslníka ptá, jestli jsou zákazníci (#238); od nejstarší. */
    public static function held(): Builder
    {
        return DB::table('contact_held_messages')->where('company_id', CompanyContext::active())->orderBy('id');
    }

    /** Zprávy zadržené z čísla `$number` (E.164), od nejstarší. */
    public static function heldAt(string $number): Builder
    {
        return self::held()->where('phone', $number);
    }

    /**
     * Zprávy zadržené z téhož čísla jako zpráva `$heldId`, od nejstarší; prázdné, když už zadržená není.
     *
     * @return list<object{phone: string, channel: string, provider: string, provider_message_id: string, body: string, conversation_key: string|null}>
     */
    public static function heldWith(string $heldId): array
    {
        /** @var list<object{phone: string, channel: string, provider: string, provider_message_id: string, body: string, conversation_key: string|null}> $held */
        $held = self::held()->whereIn('phone', self::held()->reorder()->where('id', $heldId)->select('phone'))->get()->all();

        return $held;
    }

    /**
     * Nezodpovězené otázky člena, které Bára ještě nepoložila (#1571): označí je tah, který je dostal, a jen jednou.
     *
     * @internal
     */
    public static function unraised(string $userId): Builder
    {
        return self::questions($userId)->whereNull('use_for_work')->whereNull('raised_turn_id');
    }

    /**
     * Jediné místo, kde se posouvá verze synchronizace člena a hlásí změna. Opožděná dávka
     * se starou verzí pak dostane 409. Bez řádku synchronizace není co posouvat (`null`).
     *
     * @param  array<string, mixed>  $change  co udělal řemeslník sám ({@see ContactsChanged::NO_CHANGE}); prázdné = nic
     */
    public static function bump(ActionContext $context, string $userId, array $change = []): ?int
    {
        /** @var object{id: string, version: int}|null $state */
        $state = self::state($userId)->first();
        if ($state === null) {
            return null;
        }
        $version = $state->version + 1;
        self::state($userId)->update(['version' => $version]);
        $context->record(ContactsChanged::class, $state->id, [...ContactsChanged::NO_CHANGE, ...$change, 'version' => $version]);

        return $version;
    }

    /**
     * Ohlásí změnu otázek bez posunu verze: otázky nejsou součástí seznamu hashů, takže
     * telefon kvůli nim nemá posílat celý seznam znovu (409).
     *
     * @param  array<string, mixed>  $change  jako u {@see self::bump()}
     */
    public static function announce(ActionContext $context, string $userId, array $change = []): void
    {
        /** @var object{id: string, version: int}|null $state */
        $state = self::state($userId)->first();
        if ($state !== null) {
            $context->record(ContactsChanged::class, $state->id, [...ContactsChanged::NO_CHANGE, ...$change, 'version' => $state->version]);
        }
    }

    /**
     * Vyprázdní dřívější vstupy kontaktových akcí člena v `action_invocations` (firemní RLS,
     * ne uživatelská): synchronizace, ruční označení i odpovědi na otázku, protože prozradí, kdo
     * má koho v kontaktech. Volá se po každé úspěšné synchronizaci, takže ve vstupu zůstane
     * nejvýš běžící dávka; ta jde dál idempotentně zopakovat, starší akce už ne.
     */
    public static function forgetSyncInputs(ActionContext $context, string $userId): void
    {
        foreach ([SyncContacts::class, SetContactPrivacy::class, ResolveContactConflict::class] as $type) {
            InvocationInput::clearForActor($context, $type, $userId);
        }
    }

    /**
     * Odebrání přístupu: zmizí otisky kontaktů z telefonu. Ruční označení soukromých čísel a odpovědi na otázky
     * zůstávají, protože je člen řekl sám a z přístupu k telefonu nepocházejí (zakladatel 20. 12. 2026: „Smazat jen
     * otisky z telefonu (Doporučeno)“, #1634). Vstupy jeho dřívějších akcí vyprázdní volající.
     */
    public static function forgetMember(string $userId): void
    {
        self::hashes($userId)->delete();
    }

    /**
     * Výmaz člověka u jednoho člena: hashe a soukromá označení jeho telefonních čísel členovým
     * klíčem, otázky k němu a dřívější vstupy. Klíč se odvodí jen u člena, který nějaké hashe drží. Maže i hash
     * telefonu, který uvedl zákazník sám a nikdo ho neověřil, u všech `$personIds`: sloučenému zůstává jeho vlastní.
     *
     * @param  list<string>  $personIds  člověk a všichni, kteří se do něj sloučili
     */
    public static function forgetPerson(ActionContext $context, string $userId, Person $person, array $personIds): void
    {
        if (self::hashes($userId)->exists() || self::privacy($userId)->exists()) {
            $hashes = self::hashed($userId, self::numbersToErase($person, $personIds));
            self::hashes($userId)->whereIn('hmac', $hashes)->delete();
            self::privacy($userId)->whereIn('hmac', $hashes)->delete();
        }
        self::questions($userId)->where('person_id', $person->id)->delete();
        self::forgetSyncInputs($context, $userId);
    }

    /**
     * Hashe telefonních čísel člověka klíčem člena, stejně jako je spočítá telefon. Bez čísel
     * prázdný seznam a klíč se neodvozuje.
     *
     * @return list<string>
     */
    public static function personHashes(string $userId, Person $person): array
    {
        return self::hashed($userId, self::numbers($person));
    }

    /** @return list<string> telefonní čísla člověka v E.164 */
    public static function numbers(Person $person): array
    {
        /** @var list<string> $numbers */
        $numbers = $person->identifiers()->where('type', 'phone')->pluck('value_normalized')->all();

        return $numbers;
    }

    /**
     * Všechna čísla člověka k výmazu: jeho i neověřená, která uvedl on nebo někdo z `$personIds`.
     *
     * @param  list<string>  $personIds  člověk a všichni, kteří se do něj sloučili
     * @return list<string>
     */
    public static function numbersToErase(Person $person, array $personIds): array
    {
        return array_values(array_unique([...self::numbers($person), ...self::unverifiedNumbers($personIds)]));
    }

    /**
     * @param  list<string>  $numbers
     * @return list<string>
     */
    private static function hashed(string $userId, array $numbers): array
    {
        return array_map(fn (string $number) => app(ContactKeys::class)->hash($userId, $number), $numbers);
    }

    /**
     * @param  list<string>  $personIds
     * @return list<string>
     */
    private static function unverifiedNumbers(array $personIds): array
    {
        $numbers = [];
        foreach (Person::query()->whereIn('id', $personIds)->get() as $person) {
            $number = $person->unverified_contacts['phone'] ?? null;
            if ($number !== null) {
                $numbers[] = $number;
            }
        }

        return $numbers;
    }

    /** Má člen některé číslo člověka výslovně označené jako soukromé? */
    public static function marksPrivate(string $userId, Person $person): bool
    {
        $hashes = self::personHashes($userId, $person);

        return $hashes !== [] && self::privacy($userId)->whereIn('hmac', $hashes)->exists();
    }

    /**
     * Nezodpovězené otázky člena: člověk a tah, ve kterém je Bára položila (`null` = ještě ne, #1571).
     *
     * @return list<array{person_id: string, raised_turn_id: string|null}>
     */
    public function pendingQuestions(): array
    {
        /** @var list<array{person_id: string, raised_turn_id: string|null}> $questions */
        $questions = self::questions(self::memberId())->whereNull('use_for_work')->orderBy('id')
            ->get(['person_id', 'raised_turn_id'])->map(function (object $row): array {
                /** @var string $personId */
                $personId = $row->person_id;
                /** @var string|null $raisedIn */
                $raisedIn = $row->raised_turn_id;

                return ['person_id' => (string) $personId, 'raised_turn_id' => $raisedIn];
            })->all();

        return $questions;
    }
}
