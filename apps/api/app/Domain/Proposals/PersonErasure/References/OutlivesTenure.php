<?php

namespace App\Domain\Proposals\PersonErasure\References;

use App\Domain\Actions\InvocationPeriod;
use App\Domain\Jobs\PersonErasure\JobTenure;

/**
 * Věc zakázky, jejíž obsah je o zákazníkovi i potom, co zakázka přešla na jiného (dokument se snímkem jeho údajů, #1569).
 * Kdo ji četl po převodu, četl pořád o něm.
 */
interface OutlivesTenure extends ReferencesOfJobs
{
    /**
     * Věci zakázek z `$tenure`, které jsou o tehdejším zákazníkovi i po jejím konci, a období, po které to platí.
     *
     * @return list<array{list<string>, InvocationPeriod}>
     */
    public function outliving(JobTenure $tenure): array;
}
