<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\Named;

/**
 * Odložený příkaz schválení (ADR 0041: návrh je odložený příkaz): co se po souhlasu řemeslníka
 * deterministicky provede. Každý příkaz je modul v podsložce `Commands/<Příkaz>` registrovaný
 * pod {@see ProposalsServiceProvider::COMMANDS}; exekutor se podle příkazu nevětví.
 */
interface DeferredCommand extends Named
{
    /**
     * Ověří vstup při vzniku návrhu, v kontextu jeho firmy: neplatný nebo neproveditelný
     * příkaz nesmí čekat na souhlas.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection `invalid_payload`, `command_unavailable`
     */
    public function validate(array $input): void;

    /**
     * Provede schválený příkaz přes `Actions::run` s klíčem z {@see ApprovedCommand}, takže
     * opakované vyřízení ho neprovede dvakrát.
     */
    public function execute(ApprovedCommand $command): Result;
}
