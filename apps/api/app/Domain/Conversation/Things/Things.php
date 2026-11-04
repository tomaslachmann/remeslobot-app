<?php

namespace App\Domain\Conversation\Things;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use Illuminate\Database\Eloquent\Builder;

/**
 * Věci v rozhovoru (CONTEXT: Věc; zakladatel 4. 11. 2026 v #220): co udělal parťák, tedy každý
 * záznam rozhovoru, který nenapsal řemeslník sám. Zprávy řemeslníka se nepočítají. Kdo záznam
 * píše, říká modul druhu ({@see EntryKinds::writtenBy()}); jádro druhy nezná.
 */
final readonly class Things
{
    public function __construct(private EntryKinds $kinds) {}

    /**
     * Zúží záznamy na věci.
     *
     * @param  Builder<ConversationEntry>  $entries
     * @return Builder<ConversationEntry>
     */
    public function only(Builder $entries): Builder
    {
        return $entries->whereIn('kind', $this->kinds());
    }

    /**
     * Jména druhů záznamů, které jsou věcí (píše je parťák nebo systém), pro konzumenty logu,
     * kteří znají jen druh záznamu z události.
     *
     * @return list<string>
     */
    public function kinds(): array
    {
        return $this->kinds->writtenBy(EntryAuthor::Assistant);
    }

    /** @param  Builder<ConversationEntry>  $entries */
    public function count(Builder $entries): int
    {
        return $this->only(clone $entries)->count();
    }
}
