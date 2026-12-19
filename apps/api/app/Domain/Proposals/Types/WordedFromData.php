<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/**
 * Druh návrhu, který o kartě řekne, jestli její znění složil kód z dat, ze kterých se po souhlasu jedná (#1717, review
 * #2125 S1), a z jakých faktů (živé ověření 18. 12. 2026 B1'): takové znění i jeho fakta jsou opora částky v kontrole
 * odpovědi ({@see ProposalWording::fromData()}, {@see ProposalWording::facts()}). Znění, které napsala Bára sama (otázka
 * větou, oznámení), kontrolou peněz při vzniku neprošlo a oporou není. Druh, který rozhraní nemá, znění z dat nemá
 * (fail-closed).
 */
interface WordedFromData extends ProposalType
{
    /** Složil kód znění karty z dat? Levně, bez faktů (ty u nabídky čtou databázi): jen pro otázku „je znění oporou“. */
    public function isWordedFromData(Proposal $proposal): bool;

    /**
     * `null`, když znění karty nesložil kód z dat; jinak fakta, ze kterých je složené, ve tvaru k vyslovení (položky,
     * součty), prázdné, když je druh nebo příkaz nevydá.
     *
     * @return array<string, mixed>|null
     */
    public function factsFromData(Proposal $proposal): ?array;
}
