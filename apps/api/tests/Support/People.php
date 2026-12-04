<?php

namespace Tests\Support;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Actions\ResolveSender;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;

/**
 * Harness pro testy lidí: akce za firmu přes `Actions::run` a čtení v jejím kontextu.
 */
final class People
{
    public static function run(Company $company, Action $action): Result
    {
        return CompanyActions::run($company, $action);
    }

    /**
     * Založí člověka s telefonem a vrátí jeho ID.
     *
     * @param  list<PersonRole>  $roles
     */
    public static function create(Company $company, ?string $name, string $phone, array $roles = [PersonRole::Customer]): string
    {
        $result = self::run($company, new CreatePerson($name, roles: $roles, identifiers: [['type' => 'phone', 'value' => $phone]]));

        return CompanyActions::string($result->data['person_id'] ?? null, 'Akce nevrátila ID člověka.');
    }

    /**
     * Zpráva z čísla: vrátí ID člověka, ke kterému se přiřadila.
     */
    public static function messageFrom(Company $company, string $phone): string
    {
        $result = self::run($company, new ResolveSender('phone', $phone));

        return CompanyActions::string($result->data['person_id'] ?? null, 'Akce nevrátila ID člověka.');
    }

    /** Sloučí `$from` do `$into` za řemeslníka (#1110); nepovedené sloučení shodí test. */
    public static function merge(Company $company, string $from, string $into): void
    {
        $result = CompanyActions::run($company, new MergePersons($from, $into), actor: Actor::tradesman($company->id, '0190a000-0000-7000-8000-000000000001'));
        $result->ok() || throw new \UnexpectedValueException("Sloučení se nepovedlo: {$result->reason}");
    }

    /**
     * @return array{person: Person, roles: list<string>, identifiers: list<string>}
     */
    public static function load(Company $company, string $personId): array
    {
        return CompanyContext::run($company->id, function () use ($personId) {
            $person = Person::query()->with(['roles', 'identifiers'])->findOrFail($personId);

            return [
                'person' => $person,
                'roles' => $person->roles->map(fn ($role) => $role->role->value)->sort()->values()->all(),
                'identifiers' => $person->identifiers->map(fn ($identifier) => "{$identifier->type}:{$identifier->value_normalized}")->sort()->values()->all(),
            ];
        });
    }

    public static function count(Company $company, string $table = 'persons'): int
    {
        return CompanyActions::count($company, $table);
    }

    /**
     * @return list<array{type: string, aggregate_id: string, payload: array<string, mixed>}>
     */
    public static function events(Company $company, string $prefix = 'person.'): array
    {
        return CompanyActions::events($company, $prefix);
    }

    /**
     * Člověk, kterému není kam psát: smaže jeho identifikátory. V provozu identifikátory nezanikají, proto jde
     * test mimo akce spojením vlastníka; zprávy, které z identifikátoru přišly, na něj napřed přestanou ukazovat
     * (cizí klíč `room_messages.sender_identifier_id` je `restrict`).
     */
    public static function unreachable(string $personId): void
    {
        $owner = DB::connection(Connections::OWNER);
        $identifiers = $owner->table('person_identifiers')->where('person_id', $personId);
        $owner->table('room_messages')->whereIn('sender_identifier_id', (clone $identifiers)->select('id'))->update(['sender_identifier_id' => null]);
        $identifiers->delete();
    }
}
