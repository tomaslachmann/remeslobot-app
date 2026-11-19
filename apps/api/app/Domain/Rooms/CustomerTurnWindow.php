<?php

declare(strict_types=1);

namespace App\Domain\Rooms;

/**
 * Kolik zpráv místnosti vidí jeden zákaznický tah (ADR 0041, #731): historie před vstupy a dávka
 * nejstarších nezodpovězených vstupů, zbytek vezme další tah. Stejné okno bere kontrola jeho
 * odpovědi jako slova zákazníka (`customer_said`, #1208), ať soudce nevidí víc ani míň než tah.
 */
final class CustomerTurnWindow
{
    public const int HISTORY = 20;

    public const int INPUTS = 20;
}
