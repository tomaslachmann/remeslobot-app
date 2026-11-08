<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Subjects\SubjectRef;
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
     * Ověří obsah návrhu při vzniku, včetně toho, že patří k subjektu návrhu.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection `invalid_payload`, `invalid_subject`
     */
    public function validate(array $payload, SubjectRef $subject): void;

    /**
     * JSON Schema obsahu návrhu, jak ho kontrakt API popíše aplikaci ({@see PayloadSchema}).
     * Obsah, který projde {@see validate()}, mu odpovídá. `$object` je schéma objektu JSON,
     * jehož tvar určuje jiný modul (vstup odloženého příkazu): kontrakt dá odkaz na sdílené
     * schéma, ověření obsahu `{"type": "object"}`.
     */
    public function payloadSchema(string $object): string;

    /** Smí návrh vyžadovat podpis zařízení (peníze, nevratné)? */
    public function signable(): bool;

    /**
     * Musí souhlas s tímto obsahem podepsat zařízení, ať volající žádá cokoli (příkaz
     * s penězi)? Příznak volajícího podpis jen přidá, nikdy neubere.
     *
     * @param  array<string, mixed>  $payload  obsah, který už prošel {@see validate()}
     *
     * @throws Rejection
     */
    public function requiresSignature(array $payload): bool;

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

    /**
     * Odpovědi, které návrh řemeslníkovi nabízí, ve tvaru pro {@see answer()}.
     *
     * @throws Rejection
     */
    public function answerOptions(Proposal $proposal): AnswerOptions;

    /**
     * Termíny, na které návrh odkazuje obsahem nebo subjektem; prázdné = žádný.
     *
     * @return list<string>
     *
     * @throws Rejection
     */
    public function appointmentIds(Proposal $proposal): array;

    /**
     * Vstup subjektu, který říká, co zákazník chtěl: ID poslední jeho zprávy, na kterou obsah
     * návrhu odkazuje; `null` = žádná.
     *
     * @throws Rejection
     */
    public function customerInputId(Proposal $proposal): ?string;

    /**
     * Jak zodpovězený návrh dopadne a jaký odložený příkaz se má provést.
     *
     * @throws Rejection
     */
    public function settle(Proposal $proposal): Settlement;

    /**
     * Co s otevřeným návrhem, když se vrátí přiřazení místnosti, ze které vznikl (#692).
     *
     * @throws Rejection
     */
    public function onRoomReturn(Proposal $proposal): RoomReturn;
}
