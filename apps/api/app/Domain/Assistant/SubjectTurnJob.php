<?php

namespace App\Domain\Assistant;

/**
 * Job tahu (ve frontě režimu, `TurnMode::queue()`), který běží pod zámkem subjektu ({@see SubjectLock}): když zámek nedostane,
 * vrátí se do fronty. Nový job tahu implementuje tohle rozhraní, zámek se na konkrétní joby neptá.
 */
interface SubjectTurnJob
{
    /**
     * Vrátí job do fronty za `$delay` sekund.
     *
     * @return void
     */
    public function release(int $delay = 0);
}
