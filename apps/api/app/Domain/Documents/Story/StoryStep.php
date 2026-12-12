<?php

namespace App\Domain\Documents\Story;

use Carbon\CarbonImmutable;

/**
 * Jeden krok příběhu vystaveného dokladu (#1511): co se s dokladem stalo a kdy. `$kind` je stálý kód kroku
 * (`issued`, `pdf_ready`, `sent`, `opened`, `payment_recorded`, `payment_reversed`, `correction`), `$channel` kanál
 * odeslání jen u `sent` a `$documentId` doklad, o kterém krok je, jen u `correction` (dobropis). Částky, texty
 * zpráv ani adresáti v kroku nejsou. `$seq` je pořadí události v logu, jen pro řazení kroků se stejným časem (nevrací se).
 */
final readonly class StoryStep
{
    public function __construct(
        public string $kind,
        public CarbonImmutable $at,
        public int $seq,
        public ?string $channel = null,
        public ?string $documentId = null,
    ) {}

    /** Týž krok s časem v pásmu `$timezone`. */
    public function in(string $timezone): self
    {
        return new self($this->kind, $this->at->setTimezone($timezone), $this->seq, $this->channel, $this->documentId);
    }
}
