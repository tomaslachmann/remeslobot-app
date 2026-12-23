<?php

namespace App\Domain\Papers\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\Papers\Paper;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * Krok sloučení lidí pro dokumenty bez zakázky (#2297, vzor `DocumentsMergeStep`): všechny dokumenty sloučeného člověka,
 * i zahozené, přejdou na výsledného. Nezamčený posune verzi, takže úprava připravená nad starou skončí konfliktem.
 * Zamčenému se změní jen zařazení, což dovoluje výjimka v ochraně neměnnosti (řádek `person_merges`). Verze zůstanou,
 * jak byly zapsané, i se snímkem sloučeného. Dokumenty u zakázky mají zákazníka ze zakázky a nemění se.
 */
final readonly class PapersMergeStep implements MergeStep
{
    public function name(): string
    {
        return 'papers';
    }

    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        Paper::query()->where('person_id', $from->id)->whereNull('locked_at')
            ->update(['person_id' => $into->id, 'version' => DB::raw('version + 1')]);
        Paper::query()->where('person_id', $from->id)->whereNotNull('locked_at')->update(['person_id' => $into->id]);
    }
}
