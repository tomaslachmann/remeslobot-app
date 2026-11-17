<?php

namespace App\Domain\SpendingCap\Degradations;

use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCapState;

/**
 * Funkce, která od měkkého stropu útraty nejede (K6: „při překročení měkkého stropu automatická
 * degradace“). Tvrdý strop je nad měkkým, takže i v úsporném režimu z útraty zůstane vypnutá.
 */
abstract class OffFromSoftCap implements Degradation
{
    final public function runsAt(SpendingCapState $state): bool
    {
        return $state === SpendingCapState::Below;
    }
}
