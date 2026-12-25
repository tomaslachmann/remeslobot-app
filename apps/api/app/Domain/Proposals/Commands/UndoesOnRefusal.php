<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Execution\ProposalExecutor;

/**
 * Příkaz, po kterém při odmítnutí nesmí zůstat, co se kvůli němu připravilo (zakladatel 25. 12. 2026 k odeslání nabídky:
 * „Ano, odmítnutí ji zahodí“). Zavolá ho {@see ProposalExecutor}, když řemeslník řekne ne: odmítne kartu (ťuknutím i větou),
 * nebo potvrdí nabídnuté zrušení. Stažení parťákem ani nahrazení novější kartou odmítnutí není. Jádro se podle příkazu
 * nevětví, zeptá se modulu.
 */
interface UndoesOnRefusal extends DeferredCommand
{
    /**
     * Vrátí, co se kvůli příkazu připravilo, jednou akcí pod klíčem `$refused->idempotencyKey`; `null`, když není co vrátit.
     * `$refused` nese vstup karty a v `approvedBy` toho, kdo řekl ne; aktéra složí {@see DeferredCommand::actor()}. Platí
     * kontrakt {@see DeferredCommand::execute()}: v transakci konzumenta, odmítnutí je `Result`. Na výsledku karty nic nemění.
     */
    public function refused(Actor $actor, ApprovedCommand $refused): ?Result;

    /** Doplněk věty odmítnutí z výsledku úspěšného {@see self::refused()}: co se vrátilo a co platí. */
    public function refusalNote(Result $result): string;
}
