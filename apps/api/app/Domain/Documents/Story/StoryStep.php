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
        public ?int $revisionNo = null,
        public ?string $by = null,
    ) {}

    /** Týž krok s časem v pásmu `$timezone`. */
    public function in(string $timezone): self
    {
        return new self($this->kind, $this->at->setTimezone($timezone), $this->seq, $this->channel, $this->documentId, $this->revisionNo, $this->by);
    }

    /**
     * Kroky od nejstaršího s časy v pásmu `$timezone`: `occurred_at` je čas transakce, kroky z téže transakce mají
     * stejný čas, proto o pořadí kroků se stejným časem rozhoduje pořadí událostí v logu. Jediná definice řazení
     * příběhu (doklad, nabídka).
     *
     * @param  list<self>  $steps
     * @return list<self>
     */
    public static function ordered(array $steps, string $timezone): array
    {
        usort($steps, fn (self $a, self $b) => [$a->at, $a->seq] <=> [$b->at, $b->seq]);

        return array_map(fn (self $step) => $step->in($timezone), $steps);
    }
}
