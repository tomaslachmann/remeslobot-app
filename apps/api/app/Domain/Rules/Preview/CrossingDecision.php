<?php

namespace App\Domain\Rules\Preview;

/** Co řemeslník na kartě řekl k jednomu střetu ({@see PreviewedCrossing}): „jednej sama“, nebo „ptej se dál“. */
final readonly class CrossingDecision
{
    /** @param  array{string, string}  $between  dvojice jako {@see PreviewedCrossing::$between} */
    public function __construct(public array $between, public bool $acts) {}

    /** @param  array{string, string}  $between */
    public function isAbout(array $between): bool
    {
        [$one, $other] = $this->between;

        return $between === [$one, $other] || $between === [$other, $one];
    }
}
