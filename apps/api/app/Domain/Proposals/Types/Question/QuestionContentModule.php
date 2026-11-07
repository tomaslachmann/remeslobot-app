<?php

namespace App\Domain\Proposals\Types\Question;

/**
 * Společný základ modulů obsahu otázky: výchozí vlastnosti, které modul přebije, jen když je
 * pro jeho obsah jiné. Výchozí hodnoty jsou fail-closed.
 */
abstract readonly class QuestionContentModule implements QuestionContent
{
    /** Výchozí: otázka tohoto obsahu sama předání nenahradí (fail-closed, #345 Q2). */
    public function replacesHandoff(): bool
    {
        return false;
    }

    public function supersedable(): bool
    {
        return false;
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
}
