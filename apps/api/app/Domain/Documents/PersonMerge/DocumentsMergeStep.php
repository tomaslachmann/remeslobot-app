<?php

namespace App\Domain\Documents\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\Documents\Document;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * Krok sloučení lidí pro doklady bez zakázky: všechny doklady sloučeného člověka přejdou na výsledného. Koncepty (#1885)
 * posunou verzi jako zakázky v `JobsMergeStep`, takže karta schválená nad starou verzí nic nevystaví; odběratele vezme
 * vystavení až z výsledného člověka (`Parties::buyer`). Vystavené doklady (#1882) převede výjimka v ochraně neměnnosti,
 * která dovolí změnit jen zařazení: číslo, snímek odběratele, pečeť, PDF ani verze se nemění. Faktura a její dobropisy
 * tak zůstanou zařazené stejně a čtení přes výsledného člověka je najde. Doklady u zakázky se nemění: zákazníka mají
 * ze zakázky.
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
        Document::query()->where('person_id', $from->id)->where('state', Document::ISSUED)->update(['person_id' => $into->id]);
    }
}
