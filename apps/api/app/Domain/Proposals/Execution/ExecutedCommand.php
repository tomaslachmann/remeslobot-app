<?php

namespace App\Domain\Proposals\Execution;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;

/**
 * Provedený odložený příkaz: za koho běžel a jak dopadl.
 */
final readonly class ExecutedCommand
{
    public function __construct(
        public Actor $actor,
        public Result $result,
    ) {}

    /**
     * Záznam příkazu, na který smí odkázat krok v deníku firmy: jen záznam firmy. Příkaz nad
     * daty uživatele má záznam u uživatele (`user_action_invocations`) a krok na něj neodkazuje.
     */
    public function companyInvocationId(): ?string
    {
        return $this->actor->companyId === null ? null : $this->result->invocationId;
    }
}
