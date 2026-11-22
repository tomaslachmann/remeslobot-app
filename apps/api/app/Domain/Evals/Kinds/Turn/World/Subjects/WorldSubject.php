<?php

namespace App\Domain\Evals\Kinds\Turn\World\Subjects;

use App\Domain\Evals\Kinds\Turn\World\TurnWorld;

/**
 * Nad čím v běhu případu běží tahy parťáka: místnost zákazníka, nebo rozhovor řemeslníka (#219).
 * Otevře ho seed, který rozhovor začne; běh ({@see TurnWorld}) se podle druhu nevětví: tahy
 * pouští nad subjektem a jeho přepis čte soudce i simulovaný zákazník. Nový subjekt = nový modul
 * v podsložce a seed, který ho otevře.
 */
interface WorldSubject
{
    /** Jméno subjektu tahu (`AssistantTurns::run`). */
    public function type(): string;

    /** ID subjektu tahu. */
    public function id(): string;

    /** Místnost zákazníka, nad kterou tahy běží; `null`, když subjekt místnost není (rozhovor řemeslníka). */
    public function roomId(): ?string;

    /**
     * Rozhovor od nejstaršího záznamu: kdo psal, kanál a text.
     *
     * @return list<array{from: string, channel: string, body: string}>
     */
    public function transcript(TurnWorld $world): array;
}
