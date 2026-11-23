<?php

namespace App\Domain\Rules\Kinds\NeverInitiate;

/**
 * Oblasti zpráv, na které jde omezit dohodu „nikdy nezahajuj“ (#260: `appointments`, `money`, `messages`). Oblasti jsou
 * moduly zpráv (`Rooms`), dohody je jen čtou: rozhraní je tady, implementaci (registr oblastí) zaregistruje modul zpráv,
 * takže `Rules` na `Rooms` nezávisí (review #1398 L2).
 */
interface MessageAreas
{
    /** @return list<string> jména oblastí */
    public function names(): array;

    /** O čem jsou zprávy oblasti `$name` („o penězích“), nebo `null`, když oblast není. */
    public function about(string $name): ?string;
}
