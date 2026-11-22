<?php

namespace App\Domain\CustomerPortal\Quotes\Steps\Accept;

use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\Steps\PortalStepInput;

/**
 * Dokud jednorázový kód není, přijetí se nenabízí ani neprovede: kód je před přijetím povinný (ADR 0005,
 * rozhodnutí orchestrátora k #274).
 *
 * TODO(#274): část E nahradí toto provedení skutečným kódem (vydání, ověření, pokusy, platnost).
 */
final readonly class NoAcceptanceCode implements AcceptanceCode
{
    public function offered(): bool
    {
        return false;
    }

    public function proven(PortalLink $link, PortalStepInput $input): bool
    {
        return false;
    }
}
