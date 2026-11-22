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
    /** Kód zatím není. */
    public const string MISSING = 'acceptance_code_missing';

    public function offered(PortalLink $link): bool
    {
        return false;
    }

    /** Bez nabídnutí se sem krok nedostane; kdyby ano, kód neplatí. */
    public function proven(PortalLink $link, PortalStepInput $input): string
    {
        return self::MISSING;
    }
}
