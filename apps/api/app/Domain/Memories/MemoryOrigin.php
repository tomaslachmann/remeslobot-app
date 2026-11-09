<?php

namespace App\Domain\Memories;

/**
 * Odkud Bára paměť má (CONTEXT: Paměť, návrh §4.1): řemeslník jí to řekl, všimla si toho sama,
 * dozvěděla se to při seznámení, nebo to řekl zákazník a řemeslník zvolil „Zapamatovat“
 * (poznámka od zákazníka). Stejné hodnoty hlídá CHECK `memories_origin_check`.
 *
 * TODO(#873): `from_customer` zapisuje až odložený příkaz po odpovědi „Zapamatovat“.
 */
enum MemoryOrigin: string
{
    case Said = 'said';
    case Observed = 'observed';
    case Onboarding = 'onboarding';
    case FromCustomer = 'from_customer';
}
