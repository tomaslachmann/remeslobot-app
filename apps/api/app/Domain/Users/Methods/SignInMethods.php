<?php

namespace App\Domain\Users\Methods;

use App\Domain\Users\SignIn\SignInRejected;
use App\Support\Registry\NamedRegistry;
use Throwable;

/**
 * Registr způsobů přihlášení podle jména; jméno přichází z požadavku.
 *
 * @extends NamedRegistry<SignInMethod>
 */
final class SignInMethods extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Způsob přihlášení';
    }

    protected function type(): string
    {
        return SignInMethod::class;
    }

    protected function missing(string $name): Throwable
    {
        return SignInRejected::invalidCredentials();
    }
}
