<?php

namespace App\Domain\Company\Persona;

/**
 * Jak parťák oslovuje řemeslníka (návrh §1.2, vrstva 4; #398): tyká, nebo vyká. Vize: „tyká
 * Frantovi“ (vize-v4 §5.1), proto výchozí tykání. Volba v seznámení je v mocku krok „Tykání:
 * ty / vy“ s odpověďmi „Tykej.“ / „Vykej.“ (`docs/design/bara/Remeslobot - Bára.dc.html:2050, 2066`).
 * Kód textu nerozumí, jen vybere jednu ze dvou hotových vět. Oslovení patří členovi
 * (`memberships.address_form`, #1646): řemeslník ho řekne Báře, ta navrhne kartu a po souhlasu ho
 * {@see CompanyAssistantPersonas} čte. Mění jen to, jak mluví parťák; texty aplikace tykají dál.
 */
enum TradesmanAddress: string
{
    case Informal = 'informal';
    case Formal = 'formal';

    /** Tvar textu pro toto oslovení. */
    public function pick(string $informal, string $formal): string
    {
        return match ($this) {
            self::Informal => $informal,
            self::Formal => $formal,
        };
    }
}
