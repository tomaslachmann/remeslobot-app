<?php

namespace App\Domain\Evals\Kinds\Turn\World\Subjects\Company;

use App\Domain\Evals\Kinds\Turn\World\Subjects\WorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Events\CueSubject;

/** Celá firma, nad kterou Bára drží poradu. Vlastní rozhovor nemá, přepis je prázdný. */
final readonly class CompanyWorldSubject implements WorldSubject
{
    public function __construct(private string $companyId) {}

    public function type(): string
    {
        return CueSubject::COMPANY;
    }

    public function id(): string
    {
        return $this->companyId;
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
