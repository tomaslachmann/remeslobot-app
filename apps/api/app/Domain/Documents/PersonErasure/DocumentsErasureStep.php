<?php

namespace App\Domain\Documents\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro doklady (#296, #297, ADR 0040): doklady samy zůstávají beze změny, zmizí jen důvod opravy ze vstupů
 * příkazů, které dobropisy vystavily nebo zkusily vystavit ({@see CorrectionReasons}). Zakázka s vystaveným dokladem na
 * jiného zákazníka nepřejde, takže dobropisy patří současnému.
 */
final readonly class DocumentsErasureStep implements ErasureStep
{
    public function name(): string
    {
        return 'documents';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        foreach ($personIds as $personId) {
            /** @var list<string> $documents */
            $documents = CustomerDocuments::of(Document::query(), $personId)->orderBy('id')->pluck('id')->all();
            CorrectionReasons::redact($context, $documents);
        }
    }
}
