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
     * Zakázka, které se akce týká, z agregátu načteného ve firmě akce, nikdy ze vstupu. Volá ho
     * `Actions::run` v kontextu firmy dřív, než akci provede.
     *
     * @throws ModelNotFoundException cizí nebo neexistující agregát (404, jako akce sama)
     */
    public function jobId(): string;
}
