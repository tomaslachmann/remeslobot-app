<?php

namespace App\Domain\Conversation\Things;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\NotAThing;
use Illuminate\Database\Eloquent\Builder;

/**
 * Věci v rozhovoru (CONTEXT: Věc; zakladatel 4. 11. 2026 v #220): co udělal parťák, tedy každý
 * záznam rozhovoru, který nenapsal řemeslník sám. Zprávy řemeslníka se nepočítají. Kdo záznam
 * píše, říká modul druhu ({@see EntryKinds::writtenBy()}); jádro druhy nezná. Co udělal řemeslník sám,
 * věc není, i když to do rozhovoru zapsal systém ({@see NotAThing}).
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
     * Jména druhů záznamů, které jsou věcí (píše je parťák nebo systém, kromě {@see NotAThing}), pro konzumenty logu,
     * kteří znají jen druh záznamu z události.
     *
     * @return list<string>
     */
    public function kinds(): array
    {
        return array_values(array_filter(
            $this->kinds->writtenBy(EntryAuthor::Assistant),
            fn (string $kind) => ! $this->kinds->stored($kind) instanceof NotAThing,
        ));
    }

    /** @param  Builder<ConversationEntry>  $entries */
    public function count(Builder $entries): int
    {
        return $this->only(clone $entries)->count();
    }
}
