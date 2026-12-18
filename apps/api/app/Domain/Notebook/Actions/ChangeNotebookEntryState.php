<?php

namespace App\Domain\Notebook\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Notebook\NotebookEntry;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Změní stav záznamu Zápisníku (#299, story #70 UC-3, UC-5): odškrtnout (`done`), vrátit (`open`), zrušit
 * (`cancelled`). Zrušení je stav, ne smazání; vrátit jde i zrušený záznam. Záznam, který už ve stavu je (třeba
 * mezitím odškrtnutý z telefonu), se nemění (`unchanged`). Bára mění sama na výslovný pokyn; nic nejde ven.
 *
 * Ťuknutí v aplikaci jde stejnou akcí s `$keepCancelled`: aplikace jen odškrtává a vrací, zrušené věci nevrací
 * (zruší a vrátí je jen věta); zrušený záznam je pak odmítnutí `entry_cancelled`.
 */
final readonly class ChangeNotebookEntryState implements Action, CustomerNever, FreeForUser
{
    public const string CHANGED = 'changed';

    public const string UNCHANGED = 'unchanged';

    public function __construct(public string $entryId, public string $state, public bool $keepCancelled = false) {}

    /**
     * @throws Rejection neznámý stav, zrušený záznam při `$keepCancelled`, nebo vrácení věci, která už je otevřená znovu
     * @throws ModelNotFoundException cizí nebo neexistující záznam (404)
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        if (! in_array($this->state, NotebookEntry::STATES, true)) {
            throw new Rejection('invalid_state', 'Stav záznamu je open, done, nebo cancelled.');
        }
        $entry = LockedAggregate::find(NotebookEntry::class, $this->entryId);
        if ($this->keepCancelled && $entry->state === NotebookEntry::CANCELLED) {
            throw new Rejection('entry_cancelled', 'Tahle věc je zrušená, odškrtnout ani vrátit ji tady nejde.');
        }
        if ($entry->state === $this->state) {
            return ['entry_id' => $entry->id, 'outcome' => self::UNCHANGED, 'state' => $this->state];
        }
        try {
            // Savepoint: vrácený záznam může narazit na týž už otevřený (index `notebook_entries_open_unique`).
            DB::transaction(fn () => DB::table('notebook_entries')->where('id', $entry->id)
                ->update(['state' => $this->state, 'updated_at' => now(), 'version' => DB::raw('version + 1')]));
        } catch (UniqueConstraintViolationException) {
            throw new Rejection('already_open', 'Tahle věc už v seznamu otevřená je, vrátit ji nejde.');
        }

        return ['entry_id' => $entry->id, 'outcome' => self::CHANGED, 'state' => $this->state, 'previous_state' => $entry->state];
    }
}
