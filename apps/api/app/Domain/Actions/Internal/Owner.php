<?php

namespace App\Domain\Actions\Internal;

use App\Domain\Actions\Actor;
use LogicException;

/** Tabulky a ID vlastníka příkazu podle aktéra. */
final readonly class Owner
{
    private function __construct(
        public string $id,
        public string $table,
        public string $invocationTable,
        public string $column,
    ) {}

    public static function of(Actor $actor): self
    {
        return $actor->companyId === null
            ? new self($actor->id ?? throw new LogicException('Akce nemá vlastníka.'), 'users', 'user_action_invocations', 'user_id')
            : new self($actor->companyId, 'companies', 'action_invocations', 'company_id');
    }
}
