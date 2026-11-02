<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\Named;

/**
 * Druh návrhu (CONTEXT: Návrh): oznámení, otázka, schválení. Každý druh je modul v podsložce
 * `Types/<Druh>` registrovaný pod {@see ProposalsServiceProvider::TYPES}. Jádro (vznik,
 * odpověď, navazující krok, exekutor) se podle druhu nevětví: co je platný obsah a odpověď,
 * co se stane bez odpovědi a jak návrh dopadne, říká modul. Nový druh = nový modul a registrace.
 */
interface ProposalType extends Named
{
    /**
     * Ověří obsah návrhu při vzniku.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection `invalid_payload`
     */
    public function validate(array $payload): void;

    /** Smí návrh vyžadovat podpis zařízení (peníze, nevratné)? */
    public function signable(): bool;

    /** Jméno navazujícího kroku bez odpovědi (`FollowUps`), nebo `null`. */
    public function followUp(): ?string;

    /**
     * Ověří odpověď řemeslníka a vrátí ji v uloženém tvaru.
     *
     * @param  array<string, mixed>  $answer
     *
     * @throws Rejection `invalid_answer`
     */
    public function answer(Proposal $proposal, array $answer): Answer;

    /** Jak zodpovězený návrh dopadne a jaký odložený příkaz se má provést. */
    public function settle(Proposal $proposal): Settlement;
}
