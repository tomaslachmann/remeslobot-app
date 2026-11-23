<?php

namespace App\Domain\Documents\Billing;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Alokace platných plateb (`a`) s jejich platbou (`p`): alokace stornované platby zůstávají jako stopa, ale
 * do zaplaceného se nepočítají (#52 část C). Jediné místo té podmínky: součty zaplaceného v `DocumentBilling` i výběr
 * platby ke stornu v `ReversalTarget`.
 */
final class ActiveAllocations
{
    public static function query(): Builder
    {
        return DB::table('payment_allocations as a')
            ->join('payments as p', fn (JoinClause $join) => $join->on('p.company_id', '=', 'a.company_id')->on('p.id', '=', 'a.payment_id'))
            ->whereNull('p.reversed_at');
    }
}
