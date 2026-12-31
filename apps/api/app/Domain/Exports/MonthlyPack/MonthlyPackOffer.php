<?php

namespace App\Domain\Exports\MonthlyPack;

use App\Domain\Exports\CompanyExport;
use App\Domain\Rules\Authorization\Inform;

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
     * Jak říct, že balík odešel zprávou pod klíčem `$messageKey`, podle dohod o účetní, které opravdu šel, a neúplný
     * vždy nahlas; `null`, když ho neposlala Bára podle dohody z téhle nabídky.
     */
    public function informOfSent(CompanyExport $export, ?string $messageKey): ?Inform;
}
