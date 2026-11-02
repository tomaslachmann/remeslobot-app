<?php

namespace App\Domain\Users\Consents;

use App\Domain\Users\UsersServiceProvider;
use App\Support\Registry\Named;

/**
 * Povinný souhlas při registraci (#13). Každý je modul v podsložce `Consents` registrovaný
 * pod {@see UsersServiceProvider::CONSENTS}; registrace vyžaduje všechny registrované.
 * Ukládá se jméno a verze textu, se kterou uživatel souhlasil (`user_consents`).
 */
interface Consent extends Named
{
    /** Verze textu souhlasu, kterou aplikace právě ukazuje. */
    public function version(): string;
}
