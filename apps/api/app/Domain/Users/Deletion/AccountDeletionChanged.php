<?php

namespace App\Domain\Users\Deletion;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Uživatel požádal o smazání účtu, nebo ho obnovil (#323). Účet patří uživateli, ne firmě, takže do logu událostí firmy
 * (ADR 0038) nepatří. Co platí teď, si posluchač přečte sám ({@see AccountDeletion::of()}): opožděné nebo opakované
 * zpracování tak nic nepřepne podle starého stavu.
 */
final readonly class AccountDeletionChanged implements ShouldDispatchAfterCommit
{
    public function __construct(public string $userId) {}
}
