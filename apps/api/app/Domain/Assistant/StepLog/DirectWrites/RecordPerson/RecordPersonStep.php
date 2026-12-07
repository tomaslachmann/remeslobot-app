<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\RecordPerson;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Steps\StepChange;

/**
 * Zápis člověka nebo kontaktu z věty řemeslníka (`record_person`, #1563) jako krok v deníku: `person_recorded` za nového
 * člověka (výsledek `CreatePerson` nese `person_id`), `person_contact_added` za přidaný nebo potvrzený kontakt
 * (`AddPersonIdentifier`). Kontakt, který člověk už měl, nic nezměnil a krok nemá. Jméno ani kontakt krok nenese.
 */
final class RecordPersonStep implements DirectWriteStep
{
    public function name(): string
    {
        return RecordPersonTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        $data = $result->data;
        if (isset($data['person_id'])) {
            return ['change' => StepChange::PersonRecorded->value];
        }

        return ($data['added'] ?? false) === true || ($data['confirmed'] ?? false) === true ? ['change' => StepChange::PersonContactAdded->value] : null;
    }
}
