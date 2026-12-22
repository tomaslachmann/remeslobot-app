<?php

namespace App\Domain\Evals\Kinds\Turn\World\Subjects\Job;

use App\Domain\Assistant\Subjects\Job\JobTurnSubject;
use App\Domain\Evals\Kinds\Turn\World\Subjects\WorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;

/**
 * Zakázka, nad kterou se Bára zamýšlí (#1550): její složka nese i to, co složka místnosti nemá, třeba náklady.
 * Rozhovor zakázka nemá, přepis je prázdný.
 */
final readonly class JobWorldSubject implements WorldSubject
{
    public function __construct(private string $jobId) {}

    public function type(): string
    {
        return JobTurnSubject::NAME;
    }

    public function id(): string
    {
        return $this->jobId;
    }

    public function roomId(): ?string
    {
        return null;
    }

    public function transcript(TurnWorld $world): array
    {
        return [];
    }
}
