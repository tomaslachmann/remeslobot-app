<?php

namespace App\Domain\Assistant\ToolMemory;

use App\Domain\Assistant\PersonErasure\TurnLogErasureStep;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;

/**
 * Plošné smazání paměti nástrojů firmy (CONTEXT: Paměť nástrojů, #1663, ADR 0040). Paměť je kopie textu výsledků a
 * vazbu na člověka ani na věc nemá, text se nečte (ADR 0041), proto se nemaže cíleně: po „zapomeň“ (`forget_memory`) a
 * při výmazu údajů zákazníka (krok výmazu {@see TurnLogErasureStep}, #298) se smaže celá paměť firmy a Bára si
 * věci v dalším tahu jednou dohledá znovu. Maže se hned, ne doběhnutím retence.
 *
 * Maže retenční role ({@see Connections::RETENTION}, obchází RLS, proto firma výslovně): aplikace na tabulce DELETE
 * nemá. Opakované smazání nic nezmění, takže ho volající může zopakovat po pádu.
 */
final class ToolMemoryErasure
{
    /** @return int kolik záznamů se smazalo */
    public function company(string $companyId): int
    {
        return DB::connection(Connections::RETENTION)->table('assistant_tool_records')->where('company_id', $companyId)->delete();
    }
}
