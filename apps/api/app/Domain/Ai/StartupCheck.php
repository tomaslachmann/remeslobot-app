<?php

namespace App\Domain\Ai;

use InvalidArgumentException;

/**
 * Kontrola modelu jedné úlohy při startu aplikace (#504 review B2): modul, který volá model s vlastní
 * konfigurací (třeba čtení účtenek), se zaregistruje pod {@see self::TAG} a start ho ověří po kontrole
 * režimů a konfigurace modelu. Registr leží u portu modelu, aby moduly nemusely znát tah parťáka.
 */
interface StartupCheck
{
    public const string TAG = 'ai.startup_checks';

    /**
     * Umí model úlohy přemýšlení a úsilí z konfigurace? Hláška pojmenuje úlohu a proměnné, které opravit.
     * Chybu modelu start zabalí do chyby nastavení; kontrola ji smí vyhodit i hotovou (třeba věta o změnách).
     *
     * @throws ModelFailed
     * @throws InvalidArgumentException
     */
    public function assertSupported(): void;
}
