<?php

namespace App\Domain\Ai\Calls;

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;

/**
 * Plošné smazání záznamů volání modelu firmy (`model_calls`, #298, ADR 0040) při výmazu údajů zákazníka. Záznam drží
 * celý prompt a odpověď a vazbu na člověka nemá: jméno zákazníka je i v tahu řemeslníka, ve větě o změnách nebo ve
 * shrnutí rozhovoru, a text se nečte (ADR 0041). Proto se nemaže cíleně, ale celá firma, hned a ne až doběhnutím retence.
 * Výjimkou jsou záznamy, ze kterých čte tah, který právě běží (`$keptIds`): bez nich by skončil zálohou.
 * Součty tokenů a ceny zůstávají na tazích a v útratě firmy (`company_spend_days`), ta se nemění.
 *
 * Maže retenční role ({@see Connections::RETENTION}, obchází RLS, proto firma výslovně): aplikace na tabulce DELETE
 * nemá. Je to jiné spojení než transakce volajícího, takže smazání platí hned a rollback volajícího ho nevrátí.
 * Opakované smazání nic nezmění.
 */
final class ModelCallErasure
{
    /**
     * @param  list<string>  $keptIds  záznamy, ze kterých ještě čte běžící tah; zůstanou do retence
     * @return int kolik záznamů se smazalo
     */
    public function company(string $companyId, array $keptIds = []): int
    {
        return DB::connection(Connections::RETENTION)->table('model_calls')->where('company_id', $companyId)->whereNotIn('id', $keptIds)->delete();
    }
}
