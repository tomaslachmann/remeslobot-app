<?php

namespace App\Domain\Jobs\StatusFollowers;

use App\Domain\Actions\ActionContext;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;

/**
 * Co jiný modul promítne do svých dat po změně stavu zakázky (synchronní projektor, ADR 0014), např. ztracená zakázka
 * odmítne čekající nabídky (#1534). Každý modul se zaregistruje tagem `JobsServiceProvider::STATUS_FOLLOWERS`;
 * zápis přechodu ({@see JobRecords::transition()}) projde všechny a podle druhu se nevětví.
 */
interface JobStatusFollower
{
    /**
     * Zakázka `$job` právě dostala nový stav (zamčená, v transakci akce). Pořadí zámků je zakázka, pak data modulu.
     */
    public function follow(ActionContext $context, Job $job): void;
}
