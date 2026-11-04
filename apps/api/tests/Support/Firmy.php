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
final class Firmy
{
    public static function vytvor(string $nazev): Company
    {
        $id = (string) Str::uuid7();
        app(Actions::class)->run(Actor::system($id), new CreateCompany(Str::slug($nazev).'-'.Str::lower(Str::random(4)), $nazev));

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
    public static function dve(): array
    {
        return [self::vytvor('Hájek podlahy'), self::vytvor('Novák instalace')];
    }

    public static function clen(Company $firma, User $uzivatel, string $role = 'owner'): string
    {
        $result = app(Actions::class)->run(Actor::system($firma->id), new AddMember($uzivatel->id, $role));
        UserContext::run($uzivatel->id, fn () => app(Actions::class)->run(
            Actor::tradesman($firma->id, $uzivatel->id), new AcceptMembership($result->data['membership_id']),
        ));

        return $result->data['membership_id'];
    }

    /** ID členství uživatele ve firmě. */
    public static function membershipId(Company $company, User $user): string
    {
        return CompanyContext::run($company->id, fn () => Membership::activeFor($user->id)?->id ?? throw new \LogicException('Chybí aktivní členství.'));
    }

    /** Vytvoří uživatele stejnou akcí a kontextem jako ostatní zápisy. */
    public static function user(): User
    {
        $user = User::factory()->make();
        $user->id = (string) Str::uuid7();
        app(Actions::class)->run(Actor::user($user->id), new CreateUser(['id' => $user->id, ...$user->getAttributes()]));

        return $user;
    }

    public static function memberOfBoth(Company $first, Company $second): User
    {
        $user = self::user();
        self::clen($first, $user);
        self::clen($second, $user);

        return $user;
    }
}
