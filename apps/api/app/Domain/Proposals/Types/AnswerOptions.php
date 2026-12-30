<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Commands\OffersMorning;
use Carbon\CarbonImmutable;

/**
 * Odpovědi, které druh návrhu řemeslníkovi nabízí (výpis pro aplikaci, #170). Každá volba je
 * odpověď přesně v tom tvaru, v jakém ji aplikace pošle zpět; `freeTextField` je pole odpovědi
 * vlastními slovy (`null` = jen volby). Co je platná odpověď, rozhoduje dál jen
 * {@see ProposalType::answer()}; volby ji neobcházejí. `morningAt` je okamžik, kdy by zpráva zákazníkovi
 * s volbou „Ráno v …“ odešla (#465, {@see OffersMorning}); `null` = návrh tu volbu teď nenabízí.
 */
final readonly class AnswerOptions
{
    /**
     * @param  list<array<string, mixed>>  $choices
     */
    public function __construct(
        public array $choices,
        public ?string $freeTextField = null,
        public ?CarbonImmutable $morningAt = null,
        /** Věta, na co se karta navíc ptá, když volby odpovídají na střet dvou dohod (#2470), nebo zprávu drží zákaz, který přibyl po vzniku karty (#2537); jinak `null`. */
        public ?string $because = null,
    ) {}
}
