<?php

namespace App\Domain\Proposals\Types;

/**
 * Odpovědi, které druh návrhu řemeslníkovi nabízí (výpis pro aplikaci, #170). Každá volba je
 * odpověď přesně v tom tvaru, v jakém ji aplikace pošle zpět; `freeTextField` je pole odpovědi
 * vlastními slovy (`null` = jen volby). Co je platná odpověď, rozhoduje dál jen
 * {@see ProposalType::answer()}; volby ji neobcházejí. `sendTime` říká, kdy by po souhlasu odešla
 * zpráva zákazníkovi (#2550); `null` = žádná po něm nejde.
 */
final readonly class AnswerOptions
{
    /**
     * @param  list<array<string, mixed>>  $choices
     */
    public function __construct(
        public array $choices,
        public ?string $freeTextField = null,
        public ?SendTimeOffer $sendTime = null,
        /** Věta, na co se karta navíc ptá, když volby odpovídají na střet dvou dohod (#2470), nebo zprávu drží zákaz, který přibyl po vzniku karty (#2537); jinak `null`. */
        public ?string $because = null,
    ) {}
}
