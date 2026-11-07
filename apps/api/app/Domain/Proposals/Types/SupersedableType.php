<?php

namespace App\Domain\Proposals\Types;

/** Druh návrhu rozhoduje podle uloženého obsahu, zda smí vzniknout jeho nástupce. */
interface SupersedableType extends ProposalType
{
    /** @param array<string, mixed> $payload */
    public function canSupersede(array $payload): bool;
}
