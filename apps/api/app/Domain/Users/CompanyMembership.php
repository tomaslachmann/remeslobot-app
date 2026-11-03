<?php

namespace App\Domain\Users;

use App\Domain\Company\MembershipRole;

/** Firma, ve které má uživatel aktivní členství, s jeho rolí. */
final readonly class CompanyMembership
{
    public function __construct(
        public string $companyId,
        public string $name,
        public MembershipRole $role,
    ) {}
}
