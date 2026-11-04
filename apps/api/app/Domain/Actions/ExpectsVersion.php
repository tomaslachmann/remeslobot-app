<?php

namespace App\Domain\Actions;

/**
 * Akce nese verzi agregátu, kterou volající viděl (`expectedVersion`, ADR 0038): zastaralý příkaz
 * skončí konfliktem ({@see Outcome::Conflict}). Jen u ní smí API vrátit 409 (`ActionFailure::from` nebo `ActionFailure::replayed`).
 * Akce bez verze načítá agregát pod zámkem řádku (`LockedAggregate::find`), takže konflikt nevrací.
 */
interface ExpectsVersion extends Action
{
    /** Verze agregátu, kterou volající viděl; `null` jen tam, kde ji klient smí vynechat. */
    public ?int $expectedVersion { get; }
}
