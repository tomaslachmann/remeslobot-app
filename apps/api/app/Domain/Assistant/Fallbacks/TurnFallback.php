<?php

namespace App\Domain\Assistant\Fallbacks;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\FallbackReason;
use App\Support\Registry\Named;

/**
 * Modul důvodu zálohy ({@see FallbackReason}) v podsložce `Fallbacks/<Důvod>`, registrovaný pod
 * {@see AssistantServiceProvider::FALLBACKS}; jméno modulu je hodnota důvodu. Říká, jak tah
 * zálohou skončí; otázku řemeslníkovi položí jádro vždy stejně.
 */
interface TurnFallback extends Named
{
    public function reason(): FallbackReason;

    /** Skončí tah jako neúspěšný (`failed`), ne jako hotový? */
    public function failed(): bool;

    /** Dostane zákazník od režimu zprávu (šablonu předání)? Bez vstupů není komu psát. */
    public function tellsCustomer(): bool;

    /**
     * Stačí řemeslníkovi otázka, kterou mu tah už položil? Pak záloha předání nepřidá: jedna
     * otázka řemeslníkovi za tah (rozhodnutí manažera k #379 S3). Zákazník šablonu dostane dál.
     */
    public function questionSuffices(): bool;
}
