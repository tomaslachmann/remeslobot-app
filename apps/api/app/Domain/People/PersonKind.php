<?php

namespace App\Domain\People;

/**
 * Člověk je osoba, nebo firma (CONTEXT: Člověk). Stejné hodnoty hlídá CHECK `persons_kind_check`.
 */
enum PersonKind: string
{
    case Individual = 'individual';
    case Organization = 'organization';
}
