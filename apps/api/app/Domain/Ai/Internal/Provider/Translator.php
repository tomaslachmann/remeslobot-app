<?php

namespace App\Domain\Ai\Internal\Provider;

use App\Domain\Ai\Effort;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Thinking;

/**
 * Překladač jednoho formátu API (Anthropic Messages, OpenAI Responses): čistý převod mezi
 * kanonickým formátem portu a tvarem API. Nic neposílá; to dělá transport.
 */
interface Translator
{
    /**
     * Request ve tvaru API. Obrázky načte z úložiště; neprůhledné bloky jiného formátu nebo
     * modelu vynechá.
     */
    public function request(Prompt $prompt): ProviderRequest;

    /**
     * @throws ModelFailed když model překladače přemýšlení s tímto úsilím neumí
     */
    public function assertSupports(Thinking $thinking, ?Effort $effort): void;

    /**
     * Čtenář streamu jednoho volání. Bloky a události skládá do `$reply`. Prompt je potřeba
     * k tomu, co se z odpovědi nedozvíme (u Anthropicu, jestli request mohl zapsat hodinovou cache).
     */
    public function decoder(ReplyAssembler $reply, Prompt $prompt): Decoder;
}
