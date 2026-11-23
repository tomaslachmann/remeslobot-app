<?php

namespace App\Domain\Costs;

use App\Domain\Actions\Actor;
use App\Domain\Company\CompanyRoles;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Čtení nákladů firmy z `CompanyContext::run()` na jednom místě (#504 review L5). RLS pustí čtení
 * všem členům firmy, náklady ale vidí jen vlastník (zakladatel 23. 11. 2026, #505: „Jen vlastník“),
 * proto to hlídá i tady. Součty zakázky a měsíce (#289, #293) přibudou sem.
 */
final class CostLookup
{
    /**
     * Náklad k fotce `$fileId`, nebo `null`. Jedna fotka je jeden náklad (unikát `costs.file_id`).
     *
     * TODO(#505): fotka doložená k nákladu z věty se připojí k existujícímu nákladu, ne založí druhý;
     * kandidáty bez dokladu pak bude číst tohle místo.
     */
    public static function ofFile(Actor $actor, string $fileId): ?string
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Náklady čte jen vlastník firmy.');
        }
        $id = DB::table('costs')->where('file_id', $fileId)->value('id');

        return is_string($id) ? $id : null;
    }
}
