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
 * Zakázka jako subjekt myslícího tahu (CONTEXT: Myslící tah; ADR 0044). Zatím kostra: nad zakázkou
 * se parťák jen zamýšlí a myšlení zatím vstupy nemá, takže tah nezačne a nic neudělá, stejně jako
 * nad místností. Složku zakázky a kam jde otázka řemeslníkovi přinese TODO(#224).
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

    /** Bez vstupů tah nezačne, složku zakázky nikdo nečte; TODO(#224). */
    public function describe(AssistantTurn $turn, TurnInputs $inputs): string
    {
        return '';
    }

    /** Registr návrhů zakázku nezná a bez tahu se na ni nikdo neptá; TODO(#224). */
    /** Nic, co by tah předběhlo, tu nevzniká. */
    public function overtaken(AssistantTurn $turn): bool
    {
        return false;
    }

    public function proposalSubject(): string
    {
        throw new LogicException('Návrh nad zakázkou zatím nejde založit.');
    }
}
