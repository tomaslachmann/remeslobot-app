<?php

namespace App\Domain\Company\Members;

use App\Domain\Actions\ActiveMembers;
use App\Domain\Company\Membership;

/** Členství ve firmě z kontextu podle {@see Membership::activeFor()}. */
final class CompanyActiveMembers implements ActiveMembers
{
    public function isActive(string $userId): bool
    {
        return Membership::activeFor($userId) !== null;
    }
}
