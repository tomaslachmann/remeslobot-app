<?php

namespace App\Domain\Assistant\InitiatedMessage\Writing;

/**
 * Vlastní dohoda řemeslníka „sama nepiš“, kterou smí pro jednu zprávu pustit, když ji sám chtěl (scénář 24,
 * {@see CustomerWriting::liftable()}): věta dohody na kartu a odmítnutí pro model, když se ukáže, že ji nechtěl.
 */
final readonly class LiftableBan
{
    public function __construct(public string $sentence, public string $refusal) {}
}
