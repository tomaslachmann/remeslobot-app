<?php

namespace App\Domain\Memories\Recall;

use Carbon\CarbonImmutable;

/**
 * Jedna věc, kterou si Bára vybavila (návrh vybavování v #285): co ví, odkud a odkdy.
 */
final readonly class Recalled
{
    public function __construct(
        /** ID paměti; adresu záznamu z něj skládá ten, kdo zná Šuplík. */
        public string $id,
        public string $text,
        /** Odkud to Bára ví, lidsky: „řekl ti to přímo ten, s kým teď mluvíš“, „tvůj vlastní postřeh, … neověřeno, …“. */
        public string $from,
        /** Odkdy to ví. */
        public CarbonImmutable $since,
        /** Dokdy to platí; `null` = bez omezení. */
        public ?CarbonImmutable $until,
        /** O kom nebo o čem to je: jméno člověka nebo název zakázky; `null` u paměti o řemeslníkovi, bez vazby a o zákazníkovi, před kterým Bára mluví. */
        public ?string $about,
        /** Tentýž člověk nebo zakázka jako subjekt a ID, aby šli rozeznat dva stejně pojmenovaní. Adresu z něj skládá ten, kdo zná Šuplík. */
        public ?Touched $subject,
    ) {}
}
