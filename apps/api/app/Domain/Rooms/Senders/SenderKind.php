<?php

namespace App\Domain\Rooms\Senders;

/**
 * Co se o odesílateli příchozí zprávy nebo hovoru ví před zápisem.
 */
enum SenderKind
{
    /** Člověk už existuje (identifikátor ho má, nebo ho zná adaptér). */
    case Known;
    /** Platný identifikátor, který nikdo nemá: `ResolveSender` založí člověka. */
    case New;
    /** Filtr odesílatelů ho vyřadil (soukromý kontakt, číslo řemeslníka). */
    case Excluded;
    /** Bez platného identifikátoru: skryté číslo, nic nebo neplatná hodnota. */
    case Hidden;
}
