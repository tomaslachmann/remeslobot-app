<?php

namespace App\Domain\Assistant\Modes\Customer\Channels;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr pokynů kanálu odpovědi (pod {@see AssistantServiceProvider::CUSTOMER_CHANNEL_INSTRUCTIONS}, #1036). Tah
 * se ho zeptá na kanál, kterým jde odpověď, a podle kanálu se nevětví. Nový kanál s pokyny = modul v podsložce
 * `Channels/<Kanál>` a registrace pod tagem.
 *
 * @extends NamedRegistry<ChannelInstructions>
 */
final class ChannelInstructionsRegistry extends NamedRegistry
{
    /** Pokyny kanálu `$channel`; `null`, když kanál pokyny nemá nebo kanál odpovědi není. */
    public function for(?string $channel): ?string
    {
        return $channel === null ? null : $this->find($channel)?->instructions();
    }

    protected function kind(): string
    {
        return 'Pokyny kanálu';
    }

    protected function type(): string
    {
        return ChannelInstructions::class;
    }
}
