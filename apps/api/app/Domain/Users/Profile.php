<?php

namespace App\Domain\Users;

use App\Domain\Company\Company;
use App\Domain\Company\OwnMemberships;
use App\Domain\Company\Persona\CompanyAssistant;
use App\Domain\Users\Methods\SignInMethods;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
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
        $verified = DB::table('user_identities')
            ->where('user_id', UserContext::active())
            ->whereNotNull('verified_at')
            ->pluck('kind')
            ->all();
        $missing = [];
        foreach (app(SignInMethods::class)->all() as $method) {
            if ($method->required() && ! in_array($method->name(), $verified, true)) {
                $missing[] = (string) $method->name();
            }
        }

        return $missing;
    }

    /**
     * Firmy, ve kterých má uživatel aktivní členství, s rolí a názvem. Název a parťák se čtou
     * v jednom kontextu firmy, který se otevře jen pro ověřené aktivní členství.
     *
     * @return list<CompanyMembership>
     */
    public static function companies(): array
    {
        return array_map(fn (array $membership) => CompanyContext::run($membership['company_id'], fn () => new CompanyMembership(
            $membership['company_id'],
            Company::current()->name,
            $membership['role'],
            CompanyAssistant::of($membership['company_id']),
        )), OwnMemberships::active());
    }
}
