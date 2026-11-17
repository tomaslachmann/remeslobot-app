<?php

namespace App\Domain\Assistant\Fallbacks;

use App\Domain\Assistant\Replies\HandoffTemplate;

/**
 * Společný základ modulů důvodu zálohy: jméno modulu je hodnota jeho důvodu, takže se nemůže
 * rozejít. Modul říká jen, co je pro jeho důvod jiné.
 */
abstract readonly class FallbackModule implements TurnFallback
{
    public function name(): string
    {
        return $this->reason()->value;
    }

    /** Výchozí: zákazník dostane šablonu předání. */
    public function customerTemplate(): string
    {
        return HandoffTemplate::NAME;
    }

    /** Výchozí: předání nese, co tah nezvládl (důvod, čekající nástroje), dostane ho řemeslník vždy. */
    public function questionSuffices(): bool
    {
        return false;
    }
}
