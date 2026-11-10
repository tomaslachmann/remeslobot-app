<?php

namespace App\Domain\Memories;

/**
 * Odkud Bára paměť má (CONTEXT: Paměť, návrh §4.1): řemeslník jí to řekl, všimla si toho sama,
 * dozvěděla se to při seznámení, nebo to řekl zákazník a řemeslník zvolil „Zapamatovat“
 * (poznámka od zákazníka). Stejné hodnoty hlídá CHECK `memories_origin_check`.
 */
enum MemoryOrigin: string
{
    case Said = 'said';
    case Observed = 'observed';
    case Onboarding = 'onboarding';
    case FromCustomer = 'from_customer';

    /**
     * Odkud to Bára ví, jak si to sama pamatuje. Co jí řekl ten, s kým právě mluví
     * (`$shared = false`: paměť o něm samotném, nebo to řekl pro celou firmu), ví přímo od něj.
     * U paměti společné firmě od někoho jiného jmenuje člena, když se ví, kdo to byl (`$saidBy`);
     * když se to neví, nehádá, kdo z firmy to byl. Věta vždy říká, jestli to řekl ten, s kým
     * Bára mluví, nebo někdo jiný, a vlastní postřeh je výslovně její (#936: „víš to od: Josef
     * Novák“ přisoudila tomu, s kým mluvila, a „vlastní postřeh“ četla jako jeho postřeh a
     * jistotu). Jméno stojí v 1. pádě za dvojtečkou a věty neznají rod Báry ani člena.
     */
    public function heardAs(bool $shared, ?string $saidBy): string
    {
        return match ($this) {
            self::Said => match (true) {
                ! $shared => 'řekl ti to přímo ten, s kým teď mluvíš',
                $saidBy !== null => "neřekl ti to ten, s kým teď mluvíš, ale někdo jiný z firmy: {$saidBy}",
                default => 'řekl ti to někdo z firmy, ne ten, s kým teď mluvíš',
            },
            self::Observed => 'tvůj vlastní postřeh, nikdo ti to neřekl, neověřeno, řekni to jako domněnku',
            self::Onboarding => 'ze seznámení',
            self::FromCustomer => 'řekl to zákazník, řemeslník potvrdil',
        };
    }
}
