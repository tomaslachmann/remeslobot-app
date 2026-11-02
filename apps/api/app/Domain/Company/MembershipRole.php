<?php

namespace App\Domain\Company;

/**
 * Role ve firmě (CONTEXT: Vlastník, Člen). Stejné hodnoty hlídá CHECK `memberships_role_check`.
 */
enum MembershipRole: string
{
    case Owner = 'owner';
    case Member = 'member';
}
