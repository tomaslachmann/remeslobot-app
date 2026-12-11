<?php

namespace App\Domain\Assistant\Tools\UpdateJobContact\Operations;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Job;
use App\Support\Registry\Named;

/**
 * Operace nástroje `update_job_contact` nad kontaktní osobou zakázky (nástroj na entitu): jméno je hodnota argumentu
 * `operation`. Zakázku už určil nástroj; operace volá jednu doménovou akci zakázky a vrací výsledek pro model.
 */
interface JobContactOperation extends Named
{
    /** Věta pro model do popisu nástroje: co operace dělá a jaká pole chce. */
    public function description(): string;

    public function run(Job $job, ToolCall $call, ToolRun $run): ToolOutcome;
}
