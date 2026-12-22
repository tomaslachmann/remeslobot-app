<?php

namespace App\Domain\CustomerPortal\Messages;

/**
 * Co říct, když zákazník kontakt má, ale teď na něj zprávu s odkazem do portálu poslat nejde
 * ({@see PortalMessageOutcome::UNREACHABLE}, #2035): důvod bez „nemá kontakt“ (zakladatel 11. 12. 2026: „vzdy poslat
 * na kontakt to nedava smysl jinak.“) a co dál. Jedno znění pro všechny doklady (faktura, dobropis, nabídka, předávací
 * protokol); věty o konkrétním dokladu ho jen připojí, ať se pravidlo nikde neopakuje.
 *
 * Odkaz pošle řemeslník sám tlačítkem Sdílet u dokladu (zakladatel 15. 12. 2026: „Tlačítko Sdílet v mobilu
 * (Doporučeno)“). Tlačítko je v detailu dokladu i nabídky (`SharePortalLink`, mobil #2038), věty na něj proto
 * odkazují plným zněním z #2045.
 */
final class PortalLinkSharing
{
    /** Konec věty pro řemeslníka (text karty, věta souhlasu, zpráva o neodeslaném protokolu). */
    public const string TOLD = ' Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.';

    /** Konec pokynu pro model. TODO(#746): změna textu pro model bez evalu. */
    public const string SAY = ' Na kontakt se neptej, zapsaný už má, a odkaz do své zprávy nepiš: řekni řemeslníkovi, že odkaz do portálu mu může poslat sám přes Sdílet v aplikaci.';

    /** Důvod ve větě o neodeslané zprávě („Zákazníkovi neodešla“ + důvod). */
    public const string NOT_SENT = ': kontakt má, ale teď na něj poslat nejde.'.self::TOLD;

    /** Důvod v textu karty („Zákazníkovi ji teď“ + důvod). */
    public const string CANNOT_SEND = ' nemám kudy poslat, i když kontakt má.'.self::TOLD;
}
