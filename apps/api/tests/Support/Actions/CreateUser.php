<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\CreatesOwner;
use Tests\Support\Akce\UserInsert;

/** Založí uživatele (řádek `users`) jako akce, která zakládá svého vlastníka. */
final readonly class CreateUser extends UserInsert implements CreatesOwner
{
    /** @param array<string, mixed> $row */
    public function __construct(array $row)
    {
        parent::__construct('users', $row);
    }
}
