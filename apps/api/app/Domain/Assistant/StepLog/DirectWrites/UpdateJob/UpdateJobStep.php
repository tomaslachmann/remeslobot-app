<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\UpdateJob;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\UpdateJob\UpdateJobTool;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Steps\StepChange;

/**
 * Oprava zakázky z věty řemeslníka (`update_job`, #1575, story #55 UC-3) jako krok v deníku: `job_renamed` za
 * přejmenování ({@see RenameJob}), `job_site_set` za uložení nebo potvrzení adresy ({@see SetJobSite}; výsledek nese
 * `verified`). Krok nese záznam jednoho příkazu; u volání s názvem i adresou je to uložení adresy. Název ani adresu
 * krok nenese.
 */
final class UpdateJobStep implements DirectWriteStep
{
    public function name(): string
    {
        return UpdateJobTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        if (! isset($result->data['job_id'])) {
            return null;
        }

        return ['change' => (isset($result->data['verified']) ? StepChange::JobSiteSet : StepChange::JobRenamed)->value];
    }
}
