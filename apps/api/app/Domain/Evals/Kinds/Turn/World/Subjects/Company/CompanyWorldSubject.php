<?php

namespace App\Domain\Evals\Kinds\Turn\World\Subjects\Company;

use App\Domain\Evals\Kinds\Turn\World\Subjects\WorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Events\CueSubject;

/** Firma, nad kterou se Bára zamýšlí (porada a podněty firmy, #2442). Rozhovor firma nemá, přepis je prázdný. */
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
