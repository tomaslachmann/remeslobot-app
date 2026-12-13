<?php

namespace App\Domain\Quotes\Messages;

use App\Domain\Documents\Totals\TaxNote;

/**
 * Věta o dani k částce nabídky ve zprávě zákazníkovi (#1994): pevný výčet místo textu, aby ho tvrzení šablony mohlo
 * nést. Hodnoty jsou přípony, které dává {@see TaxNote::of()}, takže věta o dani je tatáž jako v kartě a portálu.
 */
enum QuoteTaxNote: string
{
    case WithVat = ' s DPH';
    case WithoutVat = ' bez DPH';
    case NoVat = '';
}
