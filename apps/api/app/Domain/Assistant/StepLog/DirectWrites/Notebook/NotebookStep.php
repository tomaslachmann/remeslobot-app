<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\Notebook;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\Notebook\NotebookTool;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Steps\StepChange;

/**
 * Zápis do Zápisníku (`notebook`, #299) jako krok v deníku: nový záznam `notebook_entry_added`, změna stavu podle
 * nového stavu (odškrtnutí, vrácení, zrušení). Záznam, který se nezměnil (stejný otevřený, stav už platil), krok
 * nemá. Text záznamu ani název seznamu krok nenese; deník je pojmenuje ze stálé hodnoty.
 */
final class NotebookStep implements DirectWriteStep
{
    /** Výsledek akce a stav záznamu po ní => změna v deníku; nový záznam je otevřený. */
    private const array CHANGES = [
        AddNotebookEntry::ADDED => [NotebookEntry::OPEN => StepChange::NotebookEntryAdded],
        ChangeNotebookEntryState::CHANGED => [
            NotebookEntry::DONE => StepChange::NotebookEntryDone,
            NotebookEntry::OPEN => StepChange::NotebookEntryReopened,
            NotebookEntry::CANCELLED => StepChange::NotebookEntryCancelled,
        ],
    ];

    public function name(): string
    {
        return NotebookTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        $outcome = $result->data['outcome'] ?? null;
        $state = $result->data['state'] ?? NotebookEntry::OPEN;
        $change = is_string($outcome) && is_string($state) ? (self::CHANGES[$outcome][$state] ?? null) : null;

        return $change === null ? null : ['change' => $change->value];
    }
}
