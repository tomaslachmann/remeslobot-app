<?php

namespace App\Domain\Appointments;

/**
 * Kdo čas termínu navrhl (`appointments.proposed_by`). Návrh se počítá jako potvrzení strany,
 * za kterou navrhující mluví, takže termín pak čeká na druhou stranu (datový model §9.1).
 */
enum Proposer: string
{
    case Customer = 'customer';
    case Assistant = 'assistant';
    case Tradesman = 'tradesman';

    /**
     * Strana, za kterou navrhující zakládá termín: parťák drží čas za zákazníka. Nový čas
     * existujícího termínu dostane stranu z přechodu automatu (parťák s povolením oblasti navrhuje
     * i za řemeslníka); `proposed_by` pak jen říká, kdo čas navrhl.
     */
    public function side(): Side
    {
        return match ($this) {
            self::Customer, self::Assistant => Side::Customer,
            self::Tradesman => Side::Tradesman,
        };
    }
}
