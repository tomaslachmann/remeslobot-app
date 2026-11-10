<?php

namespace App\Domain\Memories;

/**
 * Co je paměť zač (návrh §4.1): fakt („klíče jsou pod rohožkou“), preference („ráno nevolat“),
 * nebo slovník řemeslníka („kolínko = přechodová lišta“). Zařazuje model, kód text nečte.
 * Stejné hodnoty hlídá CHECK `memories_kind_check`.
 */
enum MemoryKind: string
{
    case Fact = 'fact';
    case Preference = 'preference';
    case Vocabulary = 'vocabulary';
}
