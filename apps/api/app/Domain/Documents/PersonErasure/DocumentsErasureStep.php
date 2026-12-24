<?php

namespace App\Domain\Documents\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use App\Domain\Proposals\PersonErasure\References\Documents\DocumentReference;

/**
 * Krok výmazu člověka pro doklady (#296, #297, ADR 0040): doklady samy zůstávají beze změny, zmizí jen důvod opravy ze vstupů
 * příkazů, které dobropisy vystavily nebo zkusily vystavit ({@see CorrectionReasons}). Zakázka s vystaveným dokladem na
 * jiného zákazníka nepřejde, takže dobropisy patří současnému.
 */
final readonly class DocumentsErasureStep implements ErasureStep
{
    public function __construct(private DocumentReference $documents) {}

    public function name(): string
    {
        return 'documents';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        CorrectionReasons::redact($context, $this->documents->idsOfPersons($personIds));
    }
}
