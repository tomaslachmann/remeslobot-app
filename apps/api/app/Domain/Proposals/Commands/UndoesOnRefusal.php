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
     * Vrátí, co příkaz `$input` připravil, jednou akcí pod klíčem `$idempotencyKey` za řemeslníka, který řekl ne; `null`,
     * když není co vrátit. Platí kontrakt {@see DeferredCommand::execute()}: v transakci konzumenta, odmítnutí je `Result`.
     * Na výsledku odmítnutí karty nic nemění.
     *
     * @param  array<string, mixed>  $input
     */
    public function refused(Actor $tradesman, array $input, string $idempotencyKey): ?Result;

    /** Doplněk věty odmítnutí z výsledku úspěšného {@see self::refused()}: co se vrátilo a co platí; `null`, když není co dodat. */
    public function refusalNote(Result $result): ?string;
}
