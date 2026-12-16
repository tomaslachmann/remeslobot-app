<?php

namespace App\Domain\Proposals\Internal;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use Illuminate\Support\Str;

/**
 * Předchůdce nahrazení, společný akcím, které kartu stahují a zakládají nástupce s odkazem na ni (`supersedes_id`):
 * předchůdce se zamkne a nahradit smí jen kartu téhož druhu na stejném subjektu. Co smí nahradit obsah, říká každá
 * akce sama.
 */
final class Predecessors
{
    /**
     * Zamčený předchůdce `$predecessorId` nástupce `$next`; bez nástupce (karta se jen stáhne) stačí, že existuje.
     *
     * @throws Rejection `invalid_predecessor` s větou `$message`
     */
    public static function lock(string $predecessorId, ?RaiseProposal $next, string $message): Proposal
    {
        $prior = Str::isUuid($predecessorId) ? Proposal::query()->lockForUpdate()->find($predecessorId) : null;
        if ($prior === null || ($next !== null && ($prior->type !== $next->type || $prior->subject_type !== $next->subjectType || $prior->subject_id !== $next->subjectId))) {
            throw new Rejection('invalid_predecessor', $message);
        }

        return $prior;
    }
}
