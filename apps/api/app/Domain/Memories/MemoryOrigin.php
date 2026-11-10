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
     * Odkud to Bára ví, jako poznámka, kterou si k tomu sama udělala. Co jí kdo řekl o sobě
     * (`$shared = false`: paměť o řemeslníkovi, slyší ji jen on), ví přímo od něj. U paměti
     * společné firmě jmenuje člena, když se ví, kdo to byl (`$saidBy`); když se to neví, nehádá,
     * kdo z firmy to byl. Jméno stojí v 1. pádě za dvojtečkou, ať věta nehádá rod ani pád.
     */
    public function heardAs(bool $shared, ?string $saidBy): string
    {
        return match ($this) {
            self::Said => match (true) {
                ! $shared => 'víš to přímo od řemeslníka',
                $saidBy !== null => "víš to od: {$saidBy}",
                default => 'víš to od někoho z firmy',
            },
            self::Observed => 'všimla sis sama, neověřeno',
            self::Onboarding => 'ze seznámení',
            self::FromCustomer => 'řekl to zákazník, řemeslník potvrdil',
        };
    }
}
