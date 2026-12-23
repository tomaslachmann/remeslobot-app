<?php

namespace App\Domain\Files\Subjects\Person;

use App\Domain\Actions\Rejection;
use App\Domain\Files\Subjects\ErasedWithPerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\PersonCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;

/**
 * Soubor o člověku. Nový soubor ke sloučenému člověku se odmítne (`person_merged`,
 * {@see UnmergedPerson}). Starý soubor zůstane na ID sloučeného, protože identitu souboru měnit
 * nejde; čte se po ID souboru a jeho zákazník vede na výsledného ({@see PersonCustomer}).
 * Čtení souborů podle člověka musí zahrnout i ID lidí sloučených do něj (`person_merges`), stejně jako výmaz.
 */
final readonly class PersonSubject implements ErasedWithPerson
{
    public function name(): string
    {
        return 'person';
    }

    /** @throws Rejection */
    public function exists(string $id): bool
    {
        try {
            return UnmergedPerson::share($id)->exists;
        } catch (ModelNotFoundException) {
            return false;
        }
    }

    public function jobId(string $id): ?string
    {
        return null;
    }

    public function idsOfJob(string $jobId): null
    {
        return null;
    }

    public function customerId(string $id): string
    {
        return PersonCustomer::of($id);
    }

    public function whereErased(Builder $files, array $personIds): void
    {
        $files->whereIn('subject_id', $personIds);
    }

    public function keptByRetention(): bool
    {
        return false;
    }
}
