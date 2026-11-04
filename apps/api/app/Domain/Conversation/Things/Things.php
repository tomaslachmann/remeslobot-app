<?php

namespace App\Domain\Conversation\Things;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryKinds;
use Illuminate\Database\Eloquent\Builder;

/**
 * Věci v rozhovoru (CONTEXT: Věc; zakladatel 4. 11. 2026 v #220): co udělal parťák, tedy každý
 * záznam rozhovoru, který nenapsal řemeslník sám. Zprávy řemeslníka se nepočítají. Kdo záznam
 * píše, říká modul druhu; jádro druhy nezná. Jediné místo, kde se to pravidlo rozhoduje.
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
        $kinds = array_map(fn (EntryKind $kind) => $kind->name(), array_filter(
            $this->kinds->all(),
            fn (EntryKind $kind) => $kind->author() !== EntryAuthor::Tradesman,
        ));

        return $entries->whereIn('kind', array_values($kinds));
    }

    /** @param  Builder<ConversationEntry>  $entries */
    public function count(Builder $entries): int
    {
        return $this->only(clone $entries)->count();
    }
}
