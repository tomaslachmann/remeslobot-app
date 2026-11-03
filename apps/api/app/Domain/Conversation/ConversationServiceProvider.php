<?php

namespace App\Domain\Conversation;

use App\Domain\Conversation\Events\EntryAdded;
use App\Domain\Conversation\Kinds\Block\BlockKind;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalRefKind;
use App\Domain\Conversation\Kinds\StepRef\StepRefKind;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul rozhovoru: druhy záznamů jako moduly v registru a typ události. Nový druh záznamu
 * = nový modul a registrace tady.
 */
final class ConversationServiceProvider extends ServiceProvider
{
    /** Druhy záznamů rozhovoru ({@see EntryKind}). */
    public const string KINDS = 'conversation.kinds';

    public function register(): void
    {
        $this->app->tag([TextUserKind::class, TextAssistantKind::class, BlockKind::class, ProposalRefKind::class, StepRefKind::class], self::KINDS);
        EntryKinds::bind($this->app, self::KINDS);

        $this->app->tag([EntryAdded::class], EventsServiceProvider::TYPES);
    }
}
