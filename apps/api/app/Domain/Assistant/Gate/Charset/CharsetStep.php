<?php

namespace App\Domain\Assistant\Gate\Charset;

use App\Domain\Assistant\Charset\Cyrillic;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;

/**
 * Krok brány podle znakové sady (#1209): text ve vstupu jakéhokoli nástroje, v jakémkoli režimu (odpověď
 * zákazníkovi, otázka řemeslníkovi, text karty a její volby, koncept zprávy), nesmí obsahovat azbuku
 * ({@see Cyrillic}). Volání s azbukou se neprovede ani nenavrhne, model dostane výtku jako chybu nástroje
 * a napíše text znovu; opakování hlídá strop volání nástrojů tahu, po něm jede záloha jako u každého
 * odmítnutého volání. Krok nevětví podle nástroje ani režimu a nic z nástroje nepotřebuje.
 */
final readonly class CharsetStep implements GateStep
{
    public function name(): string
    {
        return 'charset';
    }

    public function decide(GateCall $call): StepVerdict
    {
        $word = Cyrillic::inJson($call->call->inputJson);

        return $word === null ? StepVerdict::pass() : StepVerdict::reject(Cyrillic::rebuke($word));
    }
}
