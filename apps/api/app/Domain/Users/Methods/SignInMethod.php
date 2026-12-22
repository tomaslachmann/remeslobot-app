<?php

namespace App\Domain\Users\Methods;

use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\UsersServiceProvider;
use App\Support\Registry\Named;
use Closure;

/**
 * Způsob přihlášení (telefon s kódem z SMS, Apple, Google). Každý je modul v podsložce
 * `Methods` registrovaný pod {@see UsersServiceProvider::SIGN_IN_METHODS}; jádro přihlášení
 * se podle způsobu nevětví. Jméno je druh identity v `user_identities.kind` a patří k němu
 * úzká funkce `find_user_id_by_{jméno}` (ADR 0038).
 */
interface SignInMethod extends Named
{
    /**
     * Ověří přihlašovací údaje a s ověřeným identifikátorem (E.164, `sub` poskytovatele)
     * zavolá `$then`. Když `$then` hodí, ověření se nespotřebuje (kód z SMS platí dál).
     *
     * @template T
     *
     * @param  array<string, mixed>  $credentials  údaje z požadavku podle {@see rules()}
     * @param  SignInOrigin  $origin  odkud pokus přišel (zámky špatných pokusů)
     * @param  Closure(string): T  $then
     * @return T
     *
     * @throws SignInRejected
     *
     * @param-immediately-invoked-callable $then
     */
    public function verify(array $credentials, SignInOrigin $origin, Closure $then): mixed;

    /** Musí ho mít každý uživatel? Chybějící povinnou identitu aplikace doptá (`missing`). */
    public function required(): bool;

    /** Musí nový uživatel při registraci tímto způsobem uvést e-mail (#210)? */
    public function registrationNeedsEmail(): bool;

    /**
     * Pravidla validace přihlašovacích údajů z požadavku (Laravel validator).
     *
     * @return array<string, list<string>>
     */
    public function rules(): array;
}
