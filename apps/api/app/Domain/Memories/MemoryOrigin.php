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

    /**
     * Odkud to Bára ví, jak by to řekla kolegyně. U toho, co jí kdo řekl, jmenuje člena, když se
     * ví, kdo to byl (`$saidBy`); jinak mluví o řemeslníkovi.
     */
    public function heardAs(?string $saidBy): string
    {
        return match ($this) {
            self::Said => 'řekl ti to '.($saidBy ?? 'řemeslník'),
            self::Observed => 'všimla sis sama, neověřeno',
            self::Onboarding => 'ze seznámení',
            self::FromCustomer => 'řekl to zákazník, řemeslník potvrdil',
        };
    }
}
