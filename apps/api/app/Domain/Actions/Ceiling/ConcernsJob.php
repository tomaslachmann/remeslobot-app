<?php

namespace App\Domain\Actions\Ceiling;

use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Akce, která se týká jedné zakázky (termín zakázky, zakázka sama): pod stropem s rozsahem zakázky
 * ({@see VerdictCeiling::onJob()}, odkaz do portálu, ADR 0047) `Actions::run` ověří, že je to zakázka
 * stropu. Akce, která zakázku nedeklaruje, pod takovým stropem neběží (fail-closed).
 */
interface ConcernsJob
{
    /**
     * Zakázka, na které akce pracuje: u akce nad existujícím agregátem (termín) z agregátu načteného
     * ve firmě akce, u akce, která agregát teprve zakládá (nový termín), její cílová zakázka.
     * `Actions::run` ji v kontextu firmy porovná se zakázkou stropu dřív, než akci provede.
     *
     * @throws ModelNotFoundException cizí nebo neexistující agregát (404, jako akce sama)
     */
    public function jobId(): string;
}
