<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\UpdateJobContact;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\UpdateJobContact\UpdateJobContactTool;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Steps\StepChange;

/**
 * Kontaktní osoba zakázky z věty řemeslníka (`update_job_contact`, #1567) jako krok v deníku: `job_contact_added` za
 * přidanou kontaktní osobu ({@see AddJobContact}). Kdo už kontaktní osobou byl, nic nezměnil a krok nemá. Jméno krok nenese.
 */
final class UpdateJobContactStep implements DirectWriteStep
{
    public function name(): string
    {
        return UpdateJobContactTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        return ($result->data['added'] ?? false) === true ? ['change' => StepChange::JobContactAdded->value] : null;
    }
}
