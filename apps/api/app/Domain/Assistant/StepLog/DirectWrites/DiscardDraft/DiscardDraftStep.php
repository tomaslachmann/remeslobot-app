<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\DiscardDraft;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\DiscardDraft\DiscardDraftTool;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Steps\StepChange;

/**
 * Zahození konceptu faktury nebo dobropisu (`discard_draft`, #1514, story #51 UC-10) jako krok v deníku:
 * `document_draft_discarded` za smazaný koncept (výsledek {@see DeleteDocumentDraft} nese `document_id`). Krok nese
 * záznam příkazu smazání; obsah konceptu, částku ani zákazníka nenese (koncept už neexistuje).
 */
final class DiscardDraftStep implements DirectWriteStep
{
    public function name(): string
    {
        return DiscardDraftTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        return isset($result->data['document_id']) ? ['change' => StepChange::DocumentDraftDiscarded->value] : null;
    }
}
