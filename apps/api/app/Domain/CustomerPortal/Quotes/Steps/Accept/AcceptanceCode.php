<?php

namespace App\Domain\CustomerPortal\Quotes\Steps\Accept;

use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\Steps\PortalStepInput;

/**
 * Jednorázový kód před přijetím nabídky (ADR 0005, #274 část E): šev, přes který portál pozná, jestli
 * „Přijímám“ smí u odkazu nabídnout a jestli příjemce odkazu kód prokázal. Krok přijetí ({@see AcceptStep})
 * i stránka se ptají jen tohoto rozhraní. Část E dodá jeho provedení (vydání, pokusy, platnost), krok
 * pro vydání kódu a pole kódu ve formuláři (`PortalStepInput`, controller); krok přijetí se nemění.
 */
interface AcceptanceCode
{
    /** Nabídne stránka příjemci odkazu `$link` „Přijímám“? Bez kódu ne; krok přijetí pak není (404). */
    public function offered(PortalLink $link): bool;

    /**
     * Prokázal příjemce odkazu kód k přijetí z tohoto formuláře? `null` = kód platí; jinak kód odmítnutí
     * (špatný kód, vyčerpané pokusy, prošlý kód…), podle kterého stránka ukáže text z `lang/cs/portal.php` (422).
     */
    public function proven(PortalLink $link, PortalStepInput $input): ?string;
}
