<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Actions\Rejection;
use App\Domain\Conversation\ConversationServiceProvider;
use App\Support\Registry\NamedRegistry;
use Throwable;

/**
 * Registr druhů záznamů rozhovoru (pod {@see ConversationServiceProvider::KINDS}). Druh přichází
 * ze vstupu příkazu, proto neznámý druh je odmítnutí, ne chyba nasazení.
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

    protected function missing(string $name): Throwable
    {
        return new Rejection('unknown_entry_kind', "Druh záznamu rozhovoru {$name} neexistuje.");
    }
}
