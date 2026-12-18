<?php

namespace App\Domain\Proposals\Withdrawals;

use App\Domain\Proposals\Proposal;

/**
 * Důvod stažení, po kterém kartu nahradil nástupce (`supersedes_id`), třeba úprava položek na kartě (#2055, #1717):
 * nástupce pak v rozhovoru nese, proč a kdo předchůdce nahradil ({@see WithdrawalReasons::replacementOf()}), ať Bára
 * nové znění nebere jako omyl a kontrola odpovědi má staré znění jako oporu. Data, ne věta za řemeslníka (ADR 0049
 * zásada 5). Druh, který nástupce nezakládá, rozhraní nemá a nástupce nese jen předchůdce a jeho znění.
 */
interface ReplacementReason extends WithdrawalReason
{
    /**
     * Kdo předchůdce `$predecessor` změnil (`by`) a další fakta druhu pro nástupce, z uložených faktů `$facts`.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    public function replacement(Proposal $predecessor, array $facts): array;
}
