<?php

namespace App\Domain\People\Roles;

/**
 * V jakém vztahu je člověk k řemeslníkovi (CONTEXT: Role). Člověk může mít víc rolí najednou.
 * Stejné hodnoty hlídá CHECK `person_roles_role_check`.
 */
enum PersonRole: string
{
    case Customer = 'customer';
    case Shop = 'shop';
    case Colleague = 'colleague';
    case Accountant = 'accountant';
    case Helper = 'helper';
}
