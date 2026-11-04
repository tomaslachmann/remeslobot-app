<?php

namespace App\Domain\Proposals\Types;

/**
 * Odpovědi, které druh návrhu řemeslníkovi nabízí (výpis pro aplikaci, #170). Každá volba je
 * odpověď přesně v tom tvaru, v jakém ji aplikace pošle zpět; `freeTextField` je pole odpovědi
 * vlastními slovy (`null` = jen volby). Co je platná odpověď, rozhoduje dál jen
 * {@see ProposalType::answer()}; volby ji neobcházejí.
 */
final readonly class AnswerOptions
{
    /**
     * @param  list<array<string, mixed>>  $choices
     */
    public function __construct(
        public array $choices,
        public ?string $freeTextField = null,
    ) {}
}
