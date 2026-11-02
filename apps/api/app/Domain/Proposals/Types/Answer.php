<?php

namespace App\Domain\Proposals\Types;

/**
 * Odpověď řemeslníka v uloženém tvaru. Závazná odpověď (souhlas s penězi nebo s něčím
 * pro zákazníka) potřebuje podpis zařízení, když ho návrh vyžaduje.
 */
final readonly class Answer
{
    /**
     * @param  array<string, mixed>  $value
     */
    public function __construct(
        public array $value,
        public bool $binding = false,
    ) {}
}
