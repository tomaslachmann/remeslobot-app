<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Support\Registry\NamedRegistry;

/**
 * Registr témat předání (#64) pod {@see AssistantServiceProvider::HANDOFF_TOPICS}. Jména jsou přesně témata
 * rozhodnutí ({@see DecisionTopic::TOPICS}).
 *
 * @extends NamedRegistry<HandoffTopic>
 */
final class HandoffTopics extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Téma předání';
    }

    protected function type(): string
    {
        return HandoffTopic::class;
    }
}
