<?php

namespace App\Domain\Papers\Files\Subject;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Files\Subjects\FileSubject;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Papers\Paper;
use App\Domain\People\PersonCustomer;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Dokument jako vlastník souboru (#2286, vzor `DocumentSubject` z #1452): PDF patří dokumentu, ne zakázce, protože dokument
 * může patřit přímo člověku a ten se může sloučit s jiným. K dokumentu, který smazal výmaz člověka, se soubor už neuloží
 * ({@see self::exists()}); zakázku ani zákazníka takový dokument nemá (`null`), aby jeho PDF šlo smazat.
 */
final class PaperSubject implements FileSubject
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
}
