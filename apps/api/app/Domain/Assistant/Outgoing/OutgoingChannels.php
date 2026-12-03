<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr kanálů odchozího textu (pod {@see AssistantServiceProvider::OUTGOING_CHANNELS}). Nový kanál = modul
 * v podsložce `Outgoing/<Kanál>` a registrace pod tagem.
 *
 * @extends NamedRegistry<OutgoingChannel>
 */
final class OutgoingChannels extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Kanál odchozího textu';
    }

    protected function type(): string
    {
        return OutgoingChannel::class;
    }
}
