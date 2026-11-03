<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Actions\Rejection;
use App\Domain\Conversation\ConversationServiceProvider;
use App\Support\Registry\NamedRegistry;
use Throwable;

/**
 * Registr druhů záznamů rozhovoru (pod {@see ConversationServiceProvider::KINDS}). Při zápisu druh
 * přichází ze vstupu příkazu, proto neznámý druh je odmítnutí ({@see get()}); uložený řádek
 * s druhem bez modulu je chyba nasazení ({@see stored()}).
 *
 * @extends NamedRegistry<EntryKind>
 */
final class EntryKinds extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh záznamu rozhovoru';
    }

    protected function type(): string
    {
        return EntryKind::class;
    }

    /** Modul druhu uloženého záznamu; chybějící modul je `LogicException`, ne odmítnutí čtenáře. */
    public function stored(string $name): EntryKind
    {
        return $this->find($name) ?? throw parent::missing($name);
    }

    protected function missing(string $name): Throwable
    {
        return new Rejection('unknown_entry_kind', "Druh záznamu rozhovoru {$name} neexistuje.");
    }
}
