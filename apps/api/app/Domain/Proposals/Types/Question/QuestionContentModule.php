<?php

namespace App\Domain\Proposals\Types\Question;

use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\RoomReturn;

/**
 * Společný základ modulů obsahu otázky: výchozí vlastnosti, které modul přebije, jen když je
 * pro jeho obsah jiné. Výchozí hodnoty jsou fail-closed. Tvar obsahu ({@see self::shape()}) říká
 * každý modul sám.
 */
abstract readonly class QuestionContentModule implements QuestionContent
{
    /** Schéma obsahu je jeho tvar ({@see self::shape()}). */
    public function payloadSchema(): string
    {
        return PayloadSchema::json($this->shape());
    }

    /** Výchozí: otázka tohoto obsahu sama předání nenahradí (fail-closed, #345 Q2). */
    public function replacesHandoff(): bool
    {
        return false;
    }

    public function supersedable(array $payload): bool
    {
        return false;
    }

    /** Výchozí: téma, které obsah nese v poli `topic_kind` (otázka z nástroje, předání z tvrzení), jinak žádné. */
    public function decisionTopic(array $payload): ?string
    {
        return DecisionTopic::of($payload);
    }

    /** Výchozí: otázku zakládá tah nebo akce, ne konzument logu. */
    public function raisedOutsideTurn(): bool
    {
        return false;
    }

    /** Výchozí: odpověď žádná zpráva parťákovi není. */
    public function spokenQuestion(array $payload): ?string
    {
        return null;
    }

    /** Výchozí: vybraná možnost, nebo jeho vlastní slova. */
    public function spokenAnswer(array $payload, array $answer): ?string
    {
        return Answer::wordsOf($answer);
    }

    /** Výchozí: Bára ji sama nezavře, řemeslník odpoví ťuknutím (fail-closed, #616). */
    public function closesInConversation(): bool
    {
        return false;
    }

    /** Výchozí: na kartu jde odpovědět i větou jako ťuknutím (#1809). */
    public function answeredBySentence(): bool
    {
        return true;
    }

    /** Výchozí: obsah na žádný termín neodkazuje. */
    public function appointmentIds(array $payload): array
    {
        return [];
    }

    /** Výchozí: obsah na žádnou zprávu zákazníka neodkazuje. */
    public function customerInputId(array $payload): ?string
    {
        return null;
    }

    /** Výchozí: odpověď u řemeslníka zůstane (fail-closed, #810). */
    public function relaysAnswer(array $answer): bool
    {
        return false;
    }

    /** Výchozí: odpověď zákazníka čekat nenechá (#1072). */
    public function leavesCustomerWaiting(array $answer): bool
    {
        return false;
    }

    /** Výchozí: člověk i kontrola dostanou totéž znění jako rozhovor (#1235). */
    public function plainQuestion(array $payload): ?string
    {
        return $this->spokenQuestion($payload);
    }

    /** Výchozí: navazující tah dostane znění pro člověka. */
    public function relayedQuestion(array $payload): ?string
    {
        return $this->plainQuestion($payload);
    }

    /** Výchozí: otázka z vrácených zpráv se zavře. */
    public function onRoomReturn(array $payload): RoomReturn
    {
        return RoomReturn::close();
    }

    /**
     * Tvar obsahu včetně `kind`: schéma pro kontrakt i seznam polí pro validaci
     * ({@see PayloadSchema::only()}). Modul ho musí říct sám, výchozí tvar není.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    abstract protected function shape(): array;
}
