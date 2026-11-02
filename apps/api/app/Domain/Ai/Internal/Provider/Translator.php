<?php

namespace App\Domain\Ai\Internal\Provider;

use App\Domain\Ai\Prompt;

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
     * Čtenář streamu jednoho volání. Bloky a události skládá do `$reply`.
     */
    public function decoder(ReplyAssembler $reply): Decoder;
}
