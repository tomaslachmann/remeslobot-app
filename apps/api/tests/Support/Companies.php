<?php

namespace Tests\Support;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\AcceptMembership;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Actions\CreateCompany;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\CreateUser;

/**
 * Harness „dvě firmy“ pro testy izolace (definice hotovo: firma A proti ID firmy B).
 */
final class Companies
{
    public static function create(string $name): Company
    {
        $id = (string) Str::uuid7();
        app(Actions::class)->run(Actor::system($id), new CreateCompany(Str::slug($name).'-'.Str::lower(Str::random(4)), $name));

        return self::find($id);
    }

    /** Firma podle ID, načtená v jejím kontextu (třeba firma založená přes API). */
    public static function find(string $id): Company
    {
        return CompanyContext::run($id, fn () => Company::query()->findOrFail($id));
    }

    /**
     * @return array{Company, Company}
     */
    public static function two(): array
    {
        return [self::create('Hájek podlahy'), self::create('Novák instalace')];
    }

    public static function addMember(Company $company, User $user, string $role = 'owner'): string
    {
        $result = app(Actions::class)->run(Actor::system($company->id), new AddMember($user->id, $role));
        UserContext::run($user->id, fn () => app(Actions::class)->run(
            Actor::tradesman($company->id, $user->id), new AcceptMembership($result->data['membership_id']),
        ));

        return $result->data['membership_id'];
    }

    /** ID členství uživatele ve firmě. */
    public static function membershipId(Company $company, User $user): string
    {
        return CompanyContext::run($company->id, fn () => Membership::activeFor($user->id)?->id ?? throw new \LogicException('Chybí aktivní členství.'));
    }

    /**
     * Vytvoří uživatele stejnou akcí a kontextem jako ostatní zápisy.
     *
     * @param  array<string, mixed>  $attributes  sloupce navíc k továrně (třeba `gender`)
     */
    public static function user(array $attributes = []): User
    {
        $user = User::factory()->make($attributes);
        $user->id = (string) Str::uuid7();
        app(Actions::class)->run(Actor::user($user->id), new CreateUser(['id' => $user->id, ...$user->getAttributes()]));

        return $user;
    }

    public static function memberOfBoth(Company $first, Company $second): User
    {
        $user = self::user();
        self::addMember($first, $user);
        self::addMember($second, $user);

        return $user;
    }
}
