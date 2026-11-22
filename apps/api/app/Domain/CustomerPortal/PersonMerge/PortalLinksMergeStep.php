<?php

namespace App\Domain\CustomerPortal\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * Krok sloučení lidí pro odkazy do portálu (#34): odkazy sloučeného člověka přejdou na výsledného,
 * je to týž člověk a odkaz už má. Jestli odkaz dál platí, rozhodne otevření: výsledný musí být
 * zákazník nebo kontaktní osoba zakázky (kontakty převádí krok zakázek).
 */
final readonly class PortalLinksMergeStep implements MergeStep
{
    public function name(): string
    {
        return 'portal_links';
    }

    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        DB::table('portal_links')->where('person_id', $from->id)->update(['person_id' => $into->id, 'updated_at' => now()]);
    }
}
