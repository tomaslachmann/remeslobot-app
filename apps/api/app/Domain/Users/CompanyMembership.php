<?php

namespace App\Domain\Users;

use App\Domain\Company\MembershipRole;
use App\Domain\Company\Persona\CompanyAssistant;

/** Firma, ve které má uživatel aktivní členství, s jeho rolí a parťákem firmy. */
final readonly class CompanyMembership
{
    public function __construct(
        public string $companyId,
        public string $name,
        public MembershipRole $role,
        public CompanyAssistant $assistant,
    ) {}
}
