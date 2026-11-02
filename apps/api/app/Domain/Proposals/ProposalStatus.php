<?php

namespace App\Domain\Proposals;

/**
 * Stav návrhu (datový model §9.3). Rozhodnout jde jen čekající návrh nebo návrh s nabídkou
 * zrušení; odpověď a stažení jsou konečné. Mlčení nikdy neznamená souhlas: schválení
 * bez odpovědi nevyprší do „schváleno“, jen nabídne zrušení.
 */
enum ProposalStatus: string
{
    case Pending = 'pending';
    case Answered = 'answered';
    case Withdrawn = 'withdrawn';
    case CancelOffered = 'cancel_offered';

    /**
     * @return list<self> stavy, ze kterých jde návrh rozhodnout (odpovědět nebo stáhnout)
     */
    public static function open(): array
    {
        return [self::Pending, self::CancelOffered];
    }
}
