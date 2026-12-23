<?php

namespace App\Domain\Papers\Files\Subject;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Files\Subjects\ErasedWithPerson;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\Papers\Files\Retention\PaperPdfRetention;
use App\Domain\Papers\Paper;
use App\Domain\People\PersonCustomer;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Query\Builder as FilesQuery;

/**
 * Dokument jako vlastník souboru (#2286, vzor `DocumentSubject` z #1452): PDF patří dokumentu, ne zakázce, protože dokument
 * může patřit přímo člověku a ten se může sloučit s jiným. K dokumentu, který smazal výmaz člověka, se soubor už neuloží
 * ({@see self::exists()}); zakázku ani zákazníka takový dokument nemá (`null`), aby jeho PDF šlo smazat.
 */
final class PaperSubject implements ErasedWithPerson
{
    public const string NAME = 'paper';

    public function name(): string
    {
        return self::NAME;
    }

    public function exists(string $id): bool
    {
        return AggregateLookup::exists(Paper::class, $id);
    }

    public function jobId(string $id): ?string
    {
        return Paper::query()->find($id)?->job_id;
    }

    public function idsOfJob(string $jobId): Builder
    {
        return Paper::query()->where('job_id', $jobId)->select('id');
    }

    public function customerId(string $id): ?string
    {
        $paper = Paper::query()->find($id);
        if (! $paper instanceof Paper) {
            return null;
        }

        return $paper->job_id === null ? PersonCustomer::of((string) $paper->person_id) : JobCustomer::of($paper->job_id);
    }

    /**
     * Volá se po kroku dokumentů: dokument, který už neexistuje, smazal výmaz, jiný důvod není. Nezamčenému dokumentu
     * zakázky, která změnila zákazníka, mohl krok smazat jen některé verze, proto jen PDF z doby, kdy zakázka byla
     * vymazaného ({@see JobTenures::strictlyOfPersons()}). PDF jiného zákazníka, které se právě ukládá a vykreslení ještě
     * nemá, tak zůstane.
     */
    public function whereErased(FilesQuery $files, array $personIds): void
    {
        $files->whereNotExists(Paper::query()->whereColumn('papers.id', 'files.subject_id')->select('id')->toBase());
        foreach (app(JobTenures::class)->strictlyOfPersons($personIds) as $tenure) {
            $files->orWhere(fn (FilesQuery $theirs) => $theirs
                ->whereIn('subject_id', Paper::query()->whereIn('job_id', $tenure->jobIds)->whereNull('locked_at')->select('id'))
                ->whereRaw(...$tenure->period->condition()));
        }
    }

    /** PDF verze, která zůstala (podepsaný dokument, verze pro jiného zákazníka), drží {@see PaperPdfRetention}. */
    public function keptByRetention(): bool
    {
        return true;
    }
}
