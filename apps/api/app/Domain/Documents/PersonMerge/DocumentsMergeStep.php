<?php

namespace App\Domain\Documents\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\Documents\Document;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * Krok sloučení lidí pro doklady (#1885): koncepty dokladů bez zakázky na sloučeného člověka přejdou na výsledného
 * a posunou verzi jako zakázky v `JobsMergeStep`, takže karta schválená nad starou verzí nic nevystaví. Odběratele
 * vezme vystavení až z výsledného člověka (`Parties::buyer`). Doklady u zakázky se nemění: zákazníka mají ze zakázky.
 * Dobropis k faktuře sloučeného člověka: koncept přejde na výsledného, faktura zůstane (TODO(#1882)).
 * TODO(#1882): vystavené doklady bez zakázky převede výjimka v ochraně neměnnosti (jen zařazení).
 */
final readonly class DocumentsMergeStep implements MergeStep
{
    public function name(): string
    {
        return 'documents';
    }

    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        Document::query()->where('person_id', $from->id)->where('state', Document::DRAFT)
            ->update(['person_id' => $into->id, 'version' => DB::raw('version + 1')]);
    }
}
