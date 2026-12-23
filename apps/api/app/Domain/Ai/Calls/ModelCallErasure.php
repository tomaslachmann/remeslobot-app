<?php

namespace App\Domain\Ai\Calls;

use App\Support\Tenancy\Connections;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Plošné smazání záznamů volání modelu firmy (`model_calls`, #298, ADR 0040) při výmazu údajů zákazníka. Záznam drží
 * celý prompt a odpověď a vazbu na člověka nemá: jméno zákazníka je i v tahu řemeslníka, ve větě o změnách nebo ve
 * shrnutí rozhovoru, a text se nečte (ADR 0041). Proto se nemaže cíleně, ale celá firma, hned a ne až doběhnutím retence.
 * Výjimkou jsou záznamy, ze kterých čte tah, který právě běží (`$kept`): bez nich by skončil zálohou.
 * Součty tokenů a ceny zůstávají na tazích a v útratě firmy (`company_spend_days`), ta se nemění.
 *
 * Maže retenční role ({@see Connections::RETENTION}, obchází RLS, proto firma výslovně): aplikace na tabulce DELETE
 * nemá. Opakované smazání nic nezmění.
 */
final class ModelCallErasure
{
    /**
     * @param  (Closure(Builder): void)|null  $kept  podmínka nad `model_calls` pro záznamy, které zůstanou do retence
     * @return int kolik záznamů se smazalo
     */
    public function company(string $companyId, ?Closure $kept = null): int
    {
        $calls = DB::connection(Connections::RETENTION)->table('model_calls')->where('company_id', $companyId);

        return ($kept === null ? $calls : $calls->whereNotExists($kept))->delete();
    }
}
