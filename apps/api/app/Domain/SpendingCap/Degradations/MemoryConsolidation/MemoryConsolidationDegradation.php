<?php

namespace App\Domain\SpendingCap\Degradations\MemoryConsolidation;

use App\Domain\SpendingCap\Degradations\Degradations;
use App\Domain\SpendingCap\Degradations\OffFromSoftCap;

/**
 * Noční konsolidace paměti (návrh §1.6, K6: nad měkkým stropem vypnutá). V kódu ještě není.
 *
 * TODO(#114): konsolidace se před voláním modelu zeptá {@see Degradations::runs()}
 *   na tento modul.
 */
final class MemoryConsolidationDegradation extends OffFromSoftCap
{
    public const string NAME = 'memory_consolidation';

    public function name(): string
    {
        return self::NAME;
    }
}
