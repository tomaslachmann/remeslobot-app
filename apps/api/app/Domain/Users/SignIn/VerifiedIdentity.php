<?php

namespace App\Domain\Users\SignIn;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Zápis identity, kterou v této transakci ověřil způsob přihlášení: jen s příznakem
 * `app.verified_identity` ji politika `user_identity_verified` pustí do `user_identities`.
 * Po chybě příznak vrátí rollback transakce. Smí ho volat jen přihlášení ({@see SignIn}) a seed
 * řemeslníka eval sady (`Evals/Kinds/Turn/Fixtures/Member`), který běží jen nad databází evalu; hlídá to
 * `tests/Arch/ModuleBoundariesTest.php`.
 */
final class VerifiedIdentity
{
    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @param-immediately-invoked-callable $write
     */
    public static function write(string $kind, string $identifier, Closure $write): mixed
    {
        DB::select("select set_config('app.verified_identity', ?, true)", ["{$kind}:{$identifier}"]);
        $result = $write();
        DB::select("select set_config('app.verified_identity', '', true)");

        return $result;
    }
}
