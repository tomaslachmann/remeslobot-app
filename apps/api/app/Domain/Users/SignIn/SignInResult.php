<?php

namespace App\Domain\Users\SignIn;

/**
 * Výsledek přihlášení: přístupový token pro mobil (ukáže se jen teď), zda vznikl nový
 * uživatel (a s ním firma) a co mu ještě chybí (`phone` po přihlášení přes Apple či Google).
 */
final readonly class SignInResult
{
    /**
     * @param  list<string>  $missing
     */
    public function __construct(
        public string $token,
        public string $userId,
        public bool $registered,
        public array $missing,
    ) {}
}
