<?php

namespace App\Domain\Assistant\Subjects\Job;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\CueSubjectState;
use App\Domain\Assistant\Subjects\ExistingSubject;
use App\Domain\Assistant\Subjects\PersonSubjects;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use Illuminate\Support\Str;

/**
 * Zakázka jako subjekt myslícího tahu (CONTEXT: Myslící tah; ADR 0044). Tah nad zakázkou začne
 * z podnětů (#1093) a jeho vstupy dává zdroj podnětů, ne subjekt. Co o zakázce tah ví, nese její složka
 * (`JobDossier`); otázka i oznámení řemeslníkovi jdou nad zakázku ({@see JobSubject}, #1158).
 */
final readonly class JobTurnSubject implements CueSubjectState, ExistingSubject, PersonSubjects, TurnSubject
{
    public const string NAME = 'job';

    public function __construct(private JobStatusPolicy $status, private OpenJobDocuments $documents) {}

    /**
     * Uzavřená je ztracená nebo zrušená zakázka. Dokončená ne: i bez dokladu je to věc, nad kterou
     * se má Bára zamyslet (třeba ještě není vyfakturovaná). Zakázka vymazaného zákazníka (#296) je uzavřená vždy, i
     * dokončená a s nezaplacenou fakturou: nikomu už psát nejde. Nezaplacenou fakturu ukáže dál porada nad celou firmou
     * (`DocumentItems`, #297).
     */
    public function closedWithoutOpenDocuments(string $subjectId): bool
    {
        if (JobCustomer::erased($subjectId)) {
            return true;
        }
        $job = Job::query()->find($subjectId);

        return $job !== null && $this->status->requiresCloseReason($job->status) && ! $this->documents->existFor($job->id);
    }

    public function name(): string
    {
        return self::NAME;
    }

    /** Zakázky, kde je člověk zákazníkem; zakázka, kde je jen kontaktní osobou, patří jinému. */
    public function subjectIdsOf(array $personIds): array
    {
        return array_values(Job::query()->whereIn('customer_person_id', $personIds)->get(['id'])->map(fn (Job $job) => $job->id)->all());
    }

    public function existsInCompany(string $subjectId): bool
    {
        return Str::isUuid($subjectId) && Job::query()->whereKey($subjectId)->exists();
    }

    public function inputs(string $subjectId, array $sources, ?string $afterId, ?string $untilId = null, bool $resume = false): TurnInputs
    {
        return new TurnInputs([], null);
    }

    /** Vlastní popis zakázka nemá: všechno o ní je ve složce, kterou myslící tah dostane za subjektem (#1158). */
    public function describe(AssistantTurn $turn, TurnInputs $inputs): string
    {
        return '';
    }

    /** Zakázka se nepřiřazuje ani nevrací jako místnost (#692), takže tah nad ní nic nepředběhne (#1158). */
    public function overtaken(AssistantTurn $turn): bool
    {
        return false;
    }

    public function proposalSubject(): string
    {
        return JobSubject::NAME;
    }
}
