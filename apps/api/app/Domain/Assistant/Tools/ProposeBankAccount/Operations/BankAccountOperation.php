<?php

namespace App\Domain\Assistant\Tools\ProposeBankAccount\Operations;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Registry\Named;

/**
 * Operace nástroje `propose_bank_account` nad bankovním účtem firmy (nástroj na entitu, #1558): jméno je hodnota
 * argumentu `operation`. Každá operace z účtu, který řekl řemeslník, složí jednu kartu s podpisem, nebo Báře řekne,
 * proč karta nevznikla. Volá se ve firmě tahu.
 */
interface BankAccountOperation extends Named
{
    /** Věta pro model do popisu nástroje: co operace dělá a jaká pole chce. */
    public function description(): string;

    /**
     * Karta pro účet `$account` (ověřený kódem z čísla, které řekl řemeslník), nebo proč nevznikla.
     *
     * @throws Rejection příkaz karty vstup odmítl
     */
    public function proposal(CzechAccountNumber $account, ToolCall $call, SubjectRef $subject): Deferral|ToolOutcome;

    /**
     * Číslo účtu, jak ho řekne Báře, z vstupu karty téhle operace; `null`, když karta účet nenese tak, aby jedna karta
     * nahradila kartu jiného účtu (pak Bára o nahrazení jiného účtu neslyší).
     *
     * @param  array<array-key, mixed>  $input
     */
    public function shown(array $input): ?string;
}
