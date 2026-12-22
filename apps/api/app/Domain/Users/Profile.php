<?php

namespace App\Domain\Users;

use App\Domain\Company\Company;
use App\Domain\Company\OwnMemberships;
use App\Domain\Company\Persona\CompanyAssistant;
use App\Domain\Users\Methods\SignInMethods;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/** Co o sobě vidí přihlášený uživatel; čte se v jeho `UserContext::run`. */
final class Profile
{
    /**
     * Povinné identity, které uživateli chybí; aplikace se na ně doptá (telefon po Apple či Google).
     *
     * @return list<string>
     */
    public static function missing(): array
    {
        $verified = self::verifiedIdentities(UserContext::active())->pluck('kind')->all();
        $missing = [];
        foreach (app(SignInMethods::class)->all() as $method) {
            if ($method->required() && ! in_array($method->name(), $verified, true)) {
                $missing[] = (string) $method->name();
            }
        }

        return $missing;
    }

    /** Pouze ověřené identity přihlášeného uživatele. Hodnoty zůstávají uvnitř modulu uživatelů. */
    public static function matchesVerifiedIdentity(string $userId, string $digest): bool
    {
        /** @var object{kind: string, identifier: string} $identity */
        foreach (self::verifiedIdentities($userId)->get(['kind', 'identifier']) as $identity) {
            $actual = hash_hmac('sha256', "{$identity->kind}:{$identity->identifier}", Config::string('app.key'));
            if (hash_equals($digest, $actual)) {
                return true;
            }
        }

        return false;
    }

    private static function verifiedIdentities(string $userId): Builder
    {
        return DB::table('user_identities')->where('user_id', $userId)->whereNotNull('verified_at');
    }

    /**
     * Firmy, ve kterých má uživatel aktivní členství, s rolí, názvem a časovým pásmem. Název, pásmo a parťák se čtou
     * v jednom kontextu firmy, který se otevře jen pro ověřené aktivní členství.
     *
     * @return list<CompanyMembership>
     */
    public static function companies(): array
    {
        return array_map(fn (array $membership) => CompanyContext::run($membership['company_id'], function () use ($membership) {
            $company = Company::current();

            return new CompanyMembership(
                $membership['company_id'],
                $company->name,
                $membership['role'],
                $company->timezone,
                CompanyAssistant::of($membership['company_id']),
            );
        }), OwnMemberships::active());
    }
}
