<?php

namespace App\Domain\Documents\Totals;

/**
 * Co k částce dokladu říct o dani ({@see TaxNote::kind()}): hodnota je přípona k částce. Výčet, ne text, aby ho mohlo
 * nést i tvrzení šablony zprávy (#1994); věta o dani má tak jedinou definici.
 */
enum VatNote: string
{
    case WithVat = ' s DPH';
    case WithoutVat = ' bez DPH';
    case NoVat = '';
}
