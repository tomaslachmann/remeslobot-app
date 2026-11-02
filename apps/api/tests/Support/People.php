<?php

namespace Tests\Support;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\ResolveSender;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Harness pro testy lidí: akce za firmu přes `Actions::run` a čtení v jejím kontextu.
 */
final class People
{
    public static function run(Company $company, Action $action): Result
    {
        return app(Actions::class)->run(Actor::system($company->id), $action);
    }

    /**
     * Založí člověka s telefonem a vrátí jeho ID.
     *
     * @param  list<PersonRole>  $roles
     */
    public static function create(Company $company, ?string $name, string $phone, array $roles = [PersonRole::Customer]): string
    {
        $result = self::run($company, new CreatePerson($name, roles: $roles, identifiers: [['type' => 'phone', 'value' => $phone]]));

        return self::string($result->data['person_id']);
    }

    /**
     * Zpráva z čísla: vrátí ID člověka, ke kterému se přiřadila.
     */
    public static function messageFrom(Company $company, string $phone): string
    {
        return self::string(self::run($company, new ResolveSender('phone', $phone))->data['person_id']);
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
        return CompanyContext::run($company->id, fn () => DB::table($table)->count());
    }

    /**
     * @return list<array{type: string, aggregate_id: string, payload: array<string, mixed>}>
     */
    public static function events(Company $company, string $prefix = 'person.'): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('domain_events')
            ->where('type', 'like', $prefix.'%')
            ->orderBy('seq')
            ->get(['type', 'aggregate_id', 'payload'])
            ->map(fn (object $event) => ['type' => $event->type, 'aggregate_id' => $event->aggregate_id, 'payload' => json_decode($event->payload, true)])
            ->all());
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : throw new \UnexpectedValueException('Akce nevrátila ID člověka.');
    }
}
