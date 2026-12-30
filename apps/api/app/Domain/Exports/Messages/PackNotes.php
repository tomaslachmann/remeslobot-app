<?php

namespace App\Domain\Exports\Messages;

use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\CompanyExport;

/** Co má řemeslník o balíku vědět, když ho Bára posílá: na kartě poslání i v oznámení, že odešel bez ní (#2538). */
final class PackNotes
{
    private const string INCOMPLETE = 'Něco v balíku chybí, seznam je v něm přiložený.';

    /** Věty za sebou s mezerou na začátku, nebo prázdný text. Volá se ve firmě exportu. */
    public static function of(CompanyExport $export): string
    {
        $pack = PackClaim::of($export);
        $unsent = UnsentMonths::before($export);

        return ($pack->beforeMonthEnd ? ' '.PackClaim::BEFORE_MONTH_END : '')
            .(SharePack::sentBefore($export) ? ' '.PackClaim::SENT_BEFORE : '')
            .($pack->incomplete ? ' '.self::INCOMPLETE : '')
            .($unsent === null ? '' : ' '.$unsent);
    }
}
