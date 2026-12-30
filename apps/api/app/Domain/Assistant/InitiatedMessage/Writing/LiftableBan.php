<?php

namespace App\Domain\Assistant\InitiatedMessage\Writing;

/**
 * Vlastní dohoda řemeslníka „sama nepiš“, kterou smí pro jednu zprávu pustit, když ji sám chtěl (scénář 24,
 * {@see CustomerWriting::liftable()}): věta dohody na kartu a odmítnutí pro model, když se ukáže, že ji nechtěl. Bez odmítnutí
 * jde o zákaz jen na zakázce, u které se neví, jestli se jí zpráva týká (scénář 14): na tu se Bára zeptá, i když píše sama od sebe.
 */
final readonly class LiftableBan
{
    public function __construct(public string $sentence, public ?string $refusal = null) {}
}
