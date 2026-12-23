<?php

namespace App\Domain\Papers;

/** Strana dokumentu, která ho má podepsat (`signers`): firma a zákazník. Podpis sám je #2289. */
enum PaperParty: string
{
    case Company = 'company';
    case Customer = 'customer';
}
