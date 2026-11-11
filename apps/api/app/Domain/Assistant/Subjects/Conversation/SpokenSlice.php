<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Conversation\ConversationEntry;

/**
 * Výřez rozhovoru ze {@see SpokenWindow::between()}: vybraná řeč a kroky mezi ní od nejstaršího, jestli
 * se vešla všechna řeč rozsahu (`complete`), pořadí poslední vybrané řeči (`lastSpoken`) a kolik kroků
 * v rozsahu se pod strop nevešlo (`omittedSteps`), ať model ví, že je nevidí.
 */
final readonly class SpokenSlice
{
    /** @param  list<ConversationEntry>  $entries */
    public function __construct(
        public array $entries,
        public bool $complete,
        public ?int $lastSpoken,
        public int $omittedSteps,
    ) {}

    /**
     * Počet vynechaných kroků pro data modelu; bez vynechaných klíč chybí.
     *
     * @return array{omitted_steps?: int}
     */
    public function omitted(): array
    {
        return $this->omittedSteps > 0 ? ['omitted_steps' => $this->omittedSteps] : [];
    }
}
