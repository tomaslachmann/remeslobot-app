<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\CreateJob;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\CreateJob\CreateJobTool;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Steps\StepChange;

/**
 * Zakázka z věty řemeslníka (`create_job`, #1573, story #55 UC-2) jako krok v deníku: `job_created` za založenou zakázku
 * (výsledek {@see CreateJob} nese `job_id`). Krok nese záznam příkazu založení; adresa a zápis k ní jsou dílčí zápisy
 * téhož volání a vlastní krok nemají. Název ani adresu krok nenese.
 */
final class CreateJobStep implements DirectWriteStep
{
    public function name(): string
    {
        return CreateJobTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        return isset($result->data['job_id']) ? ['change' => StepChange::JobCreated->value] : null;
    }
}
