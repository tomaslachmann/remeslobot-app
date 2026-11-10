<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Conversation\ConversationEntry;

/**
 * Druh záznamu, jehož obsah pro model je mimo záznam i mimo pohled aplikace: odkaz na krok nese, co Bára
 * udělala, komu a s jakým stavem (#291). Data dostane jen model (historie tahu, shrnutí, věta o změnách);
 * aplikace má pro krok vlastní pohled (deník). Modul je čte najednou pro všechny záznamy svého druhu.
 */
interface EntryFacts extends EntryKind
{
    /**
     * Data pro model k záznamům tohoto druhu (data, ne pokyny); záznam, o kterém modul nic neví, chybí.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array<string, mixed>> podle ID záznamu
     */
    public function facts(array $entries): array;
}
