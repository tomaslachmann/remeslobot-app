<?php

namespace App\Domain\Exports\MonthlyPack;

use App\Domain\Exports\CompanyExport;
use App\Domain\Proposals\Informing\About;

/**
 * Port toho, co Bára udělá s hotovým balíkem pro účetní: nabídne ho kartou, nebo ten, který složila sama
 * (`ScheduledMonthlyPack`), podle dohody účetní rovnou pošle. Volá se ve firmě balíku; opakované volání nic nezdvojí.
 */
interface MonthlyPackOffer
{
    /**
     * Otázka, bez které balík poslat nejde, protože není komu, a ID účetních, o kterých je; jinak `null`.
     *
     * @return array{string, list<string>}|null
     */
    public function offer(CompanyExport $export): ?array;

    /**
     * O čem je oznámení, že balík odešel zprávou pod klíčem `$messageKey`; `null`, když ho neposlala Bára podle dohody z téhle nabídky.
     */
    public function aboutSent(CompanyExport $export, ?string $messageKey): ?About;
}
