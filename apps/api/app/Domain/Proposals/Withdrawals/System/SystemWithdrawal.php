<?php

namespace App\Domain\Proposals\Withdrawals\System;

use App\Domain\Actions\ActorKind;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Withdrawals\WithdrawalReason;

/**
 * Kartu stáhl systém bez člověka (#1717 A3, zakladatel 18. 12. 2026: „Fakt jen pro Báru (Doporučeno)“): nahrazení,
 * vypršení, stažení z jiného místa (selhaná doručenka, karta pozbyla smyslu, odpojená místnost…). Je to důvod každého
 * stažení parťákem, které jiný důvod nemá ({@see WithdrawProposal}, jediné místo), takže volající místa nic předávat
 * nemusí. Fakt výsledku `withdrawn` řekne Báře, že kartu nevyřídil člověk, a kdo ji stáhl (`by`: `assistant`, když
 * ona sama v tahu uživatele, jinak `system`; určí to aktér stažení), a kartu, která ji nahradila
 * (`new_card_id`), když nějaká je. Je to podklad, ne pokyn k řeči ani věta za řemeslníka (ADR 0049 zásada 5): v jeho
 * rozhovoru se nic nového neukáže a tah to nespustí.
 */
final readonly class SystemWithdrawal implements WithdrawalReason
{
    /** Jméno důvodu; uloží ho akce stažení i s tím, za koho ({@see WithdrawProposal}). */
    public const string NAME = 'system';

    public function name(): string
    {
        return self::NAME;
    }

    public function facts(Proposal $card, array $facts): array
    {
        $by = $facts['by'] ?? null;

        return ['withdrawn' => array_filter(['by' => is_string($by) ? $by : ActorKind::System->value, 'new_card_id' => $card->successorId()], fn (?string $value) => $value !== null)];
    }
}
