<?php

namespace App\Domain\Notebook\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Notebook\Events\NotebookEntryStateChanged;
use App\Domain\Notebook\NotebookEntry;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Změní stav záznamu Zápisníku (#299, story #70 UC-3, UC-5): odškrtnout (`done`), vrátit (`open`), zrušit
 * (`cancelled`). Zrušení je stav, ne smazání; vrátit jde i zrušený záznam. Záznam, který už ve stavu je (třeba
 * mezitím odškrtnutý z telefonu), se nemění (`unchanged`). Hotový nebo zrušený záznam už nic nepřipomíná: čas a opakování
 * se vymažou (zrušení po odeslaném upozornění tak ruší jen další výskyty, #300). Bára mění sama na výslovný pokyn; nic nejde ven.
 */
final readonly class ChangeNotebookEntryState implements Action, CustomerNever, FreeForUser
{
    public const string CHANGED = 'changed';

    public const string UNCHANGED = 'unchanged';

    public function __construct(public string $entryId, public string $state) {}

    /**
     * @throws Rejection neznámý stav, nebo vrácení věci, která už je otevřená znovu
     * @throws ModelNotFoundException cizí nebo neexistující záznam (404)
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        if (! in_array($this->state, NotebookEntry::STATES, true)) {
            throw new Rejection('invalid_state', 'Stav záznamu je open, done, nebo cancelled.');
        }
        $entry = LockedAggregate::find(NotebookEntry::class, $this->entryId);
        if ($entry->state === $this->state) {
            return ['entry_id' => $entry->id, 'outcome' => self::UNCHANGED, 'state' => $this->state];
        }
        try {
            // Savepoint: vrácený záznam může narazit na týž už otevřený (index `notebook_entries_open_unique`).
            DB::transaction(fn () => DB::table('notebook_entries')->where('id', $entry->id)
                ->update([
                    'state' => $this->state, 'updated_at' => now(), 'version' => DB::raw('version + 1'),
                    ...($this->state === NotebookEntry::OPEN ? [] : ['remind_at' => null, 'recurrence' => null]),
                ]));
        } catch (UniqueConstraintViolationException) {
            throw new Rejection('already_open', 'Tahle věc už v seznamu otevřená je, vrátit ji nejde.');
        }
        $context->record(NotebookEntryStateChanged::class, $entry->id, ['state' => $this->state, 'previous_state' => $entry->state]);

        return ['entry_id' => $entry->id, 'outcome' => self::CHANGED, 'state' => $this->state, 'previous_state' => $entry->state];
    }
}
