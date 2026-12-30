<?php

namespace App\Domain\Exports\Kinds\AccountantPack\Monthly;

use App\Domain\Exports\CompanyExport;
use App\Domain\Rules\Authorization\Inform;

/**
 * Port toho, co Bára udělá s hotovým balíkem, který složila sama ({@see MonthlyPackCommand}): nabídne ho kartou, nebo ho
 * podle dohody účetní rovnou pošle. Volá se ve firmě balíku; opakované volání nic nezdvojí.
 */
interface MonthlyPackOffer
{
    /** @return string|null otázka, bez které balík poslat nejde, protože není komu; `null`, když ji řemeslník nedostane */
    public function offer(CompanyExport $export, Inform $inform): ?string;

    /** Poslala Bára zprávu pod klíčem `$messageKey` z téhle nabídky podle dohody, bez řemeslníkova souhlasu? */
    public function sentByAgreement(CompanyExport $export, ?string $messageKey): bool;
}
