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
     * TODO(#1461): fotka doložená k nákladu z věty se připojí k existujícímu nákladu, ne založí druhý;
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

    /**
     * Údaje nákladu `$costId`, jak jsou zapsané: co Bára řekne o přečtené nebo už dřív zapsané účtence.
     *
     * @return array{supplier: ?string, purchased_on: ?string, total: ?int, currency: ?string, vat_amount: ?int, job_id: ?string, unclear: list<string>}
     */
    public static function details(Actor $actor, string $costId): array
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Náklady čte jen vlastník firmy.');
        }
        $row = DB::table('costs')->where('id', $costId)->first(['supplier', 'purchased_on', 'total', 'currency', 'vat_amount', 'job_id', 'unclear_fields'])
            ?? throw new LogicException('Náklad nebyl nalezen.');
        $string = fn (string $key): ?string => is_string($row->{$key}) ? $row->{$key} : null;
        $int = fn (string $key): ?int => is_int($row->{$key}) ? $row->{$key} : null;

        return [
            'supplier' => $string('supplier'), 'purchased_on' => $string('purchased_on'), 'total' => $int('total'),
            'currency' => $string('currency'), 'vat_amount' => $int('vat_amount'), 'job_id' => $string('job_id'),
            'unclear' => array_values(array_filter((array) json_decode(is_string($row->unclear_fields) ? $row->unclear_fields : '[]', true), is_string(...))),
        ];
    }
}
