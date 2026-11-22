<?php

namespace App\Domain\CustomerPortal\Quotes\Steps\Accept;

use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\Steps\PortalStepInput;

/**
 * Jednorázový kód před přijetím nabídky (ADR 0005, #274 část E): šev, přes který portál pozná, jestli
 * „Přijímám“ smí nabídnout a jestli příjemce odkazu kód prokázal. Krok přijetí ({@see AcceptStep}) i stránka
 * se ptají jen tohoto rozhraní, takže část E dodá jen jeho provedení a krok se nemění.
 */
interface AcceptanceCode
{
    /** Nabídne stránka zákazníkovi „Přijímám“? Bez kódu ne. */
    public function offered(): bool;

    /** Prokázal příjemce odkazu `$link` kód k přijetí z tohoto formuláře? */
    public function proven(PortalLink $link, PortalStepInput $input): bool;
}
