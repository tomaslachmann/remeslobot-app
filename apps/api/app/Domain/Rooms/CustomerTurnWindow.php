<?php

declare(strict_types=1);

namespace App\Domain\Rooms;

/**
 * Kolik zpráv místnosti vidí jeden zákaznický tah (ADR 0041, #731): historie před vstupy a dávka
 * nejstarších nezodpovězených vstupů, zbytek vezme další tah. Kontrola jeho odpovědi z nich skládá
 * strop pro slova zákazníka (`customer_said`, #1208): nejvýš tolik zpráv, kolik tah mohl vidět.
 */
final class CustomerTurnWindow
{
    public const int HISTORY = 20;

    public const int INPUTS = 20;
}
