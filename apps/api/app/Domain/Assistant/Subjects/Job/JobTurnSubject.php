<?php

namespace App\Domain\Assistant\Subjects\Job;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\CueSubjectState;
use App\Domain\Assistant\Subjects\ExistingSubject;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatusPolicy;
use Illuminate\Support\Str;
use LogicException;

/**
 * Zakázka jako subjekt myslícího tahu (CONTEXT: Myslící tah; ADR 0044). Tah nad zakázkou začne
 * z podnětů (#1093) a jeho vstupy dává zdroj podnětů, ne subjekt. Popis zakázky (složku) a kam jde
 * otázka řemeslníkovi přinese TODO(#1158).
 */
final readonly class JobTurnSubject implements CueSubjectState, ExistingSubject, TurnSubject
{
    public const string NAME = 'job';

    public function __construct(private JobStatusPolicy $status, private OpenJobDocuments $documents) {}

    /**
     * Uzavřená je ztracená nebo zrušená zakázka. Dokončená ne: i bez dokladu je to věc, nad kterou
     * se má Bára zamyslet (třeba ještě není vyfakturovaná).
     */
    public function closedWithoutOpenDocuments(string $subjectId): bool
    {
        $job = Job::query()->find($subjectId);

        return $job !== null && $this->status->requiresCloseReason($job->status) && ! $this->documents->existFor($job->id);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function existsInCompany(string $subjectId): bool
    {
        return Str::isUuid($subjectId) && Job::query()->whereKey($subjectId)->exists();
    }

    public function inputs(string $subjectId, array $sources, ?string $afterId, ?string $untilId = null, bool $resume = false): TurnInputs
    {
        return new TurnInputs([], null);
    }

    /** Popis zakázky pro tah zatím prázdný; složku zakázky přinese TODO(#1158). */
    public function describe(AssistantTurn $turn, TurnInputs $inputs): string
    {
        return '';
    }

    /** Nic, co by tah předběhlo, tu nevzniká: registr návrhů zakázku nezná; TODO(#1158). */
    public function overtaken(AssistantTurn $turn): bool
    {
        return false;
    }

    public function proposalSubject(): string
    {
        throw new LogicException('Návrh nad zakázkou zatím nejde založit.');
    }
}
