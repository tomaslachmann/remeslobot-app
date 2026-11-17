<?php

namespace App\Domain\SpendingCap\Thresholds;

use App\Domain\SpendingCap\SpendingCapServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr hranic útraty firmy (pod {@see SpendingCapServiceProvider::THRESHOLDS}).
 *
 * @extends NamedRegistry<SpendThreshold>
 */
final class SpendThresholds extends NamedRegistry
{
    /**
     * Hranice, které útrata `$hellers` za měsíc dosáhla, od nejnižší částky.
     *
     * @return list<SpendThreshold>
     */
    public function reachedBy(int $hellers): array
    {
        $reached = array_values(array_filter($this->all(), fn (SpendThreshold $threshold) => $hellers >= $threshold->hellers()));
        usort($reached, fn (SpendThreshold $a, SpendThreshold $b) => $a->hellers() <=> $b->hellers());

        return $reached;
    }

    protected function kind(): string
    {
        return 'Hranice útraty';
    }

    protected function type(): string
    {
        return SpendThreshold::class;
    }
}
