<?php

namespace App\Domain\People\Roles;

/**
 * V jakém vztahu je člověk k řemeslníkovi (CONTEXT: Role). Člověk může mít víc rolí najednou.
 * Stejné hodnoty hlídá CHECK `person_roles_role_check`.
 *
 * Role je zatím jen hodnota bez chování, proto enum (schválil zakladatel). Až role dostanou
 * chování, ve kterém by se jádro větvilo podle role, převedou se na moduly za rozhraním
 * v registru: issue #132.
 */
enum PersonRole: string
{
    case Customer = 'customer';
    case Shop = 'shop';
    case Colleague = 'colleague';
    case Accountant = 'accountant';
    case Helper = 'helper';
}
