<?php

namespace App\Domain\CustomerPortal\Messages;

/**
 * Co dál, když zákazník kontakt má, ale teď na něj zprávu s odkazem do portálu poslat nejde
 * ({@see PortalMessageOutcome::UNREACHABLE}, #2035): odkaz mu řemeslník pošle sám tlačítkem Sdílet u dokladu v aplikaci
 * (zakladatel 15. 12. 2026: „Tlačítko Sdílet v mobilu (Doporučeno)“). Jedno znění pro všechny doklady (faktura,
 * dobropis, nabídka, předávací protokol); věty o konkrétním dokladu ho jen připojí, ať se pravidlo nikde neopakuje.
 * Bára odkaz do své zprávy nepíše a na kontakt se neptá: zapsaný je, další by nepomohl.
 * TODO(#2038): tlačítko Sdílet v mobilu.
 */
final class PortalLinkSharing
{
    /** Konec věty pro řemeslníka (text karty, věta souhlasu, zpráva o neodeslaném protokolu). */
    public const string TOLD = ' Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.';

    /** Konec pokynu pro model. TODO(#746): změna textu pro model bez evalu. */
    public const string SAY = ' Na kontakt se neptej, zapsaný už má, a odkaz do své zprávy nepiš: řekni řemeslníkovi, že odkaz do portálu mu může poslat sám přes Sdílet v aplikaci.';
}
