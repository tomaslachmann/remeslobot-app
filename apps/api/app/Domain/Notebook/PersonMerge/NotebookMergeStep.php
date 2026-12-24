<?php

namespace App\Domain\Notebook\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * Krok sloučení lidí pro Zápisník (#1569): záznam o sloučeném člověku je nově o výsledném, bez duplicit. Text ani verze
 * záznamu se nemění. Záznamy u zakázek převede krok zakázek.
 */
final readonly class NotebookMergeStep implements MergeStep
{
    public function name(): string
    {
        return 'notebook';
    }

    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        $alreadyInto = DB::table('notebook_entry_people')->where('person_id', $into->id)->select('entry_id');
        DB::table('notebook_entry_people')->where('person_id', $from->id)->whereIn('entry_id', $alreadyInto)->delete();
        DB::table('notebook_entry_people')->where('person_id', $from->id)->update(['person_id' => $into->id]);
    }
}
