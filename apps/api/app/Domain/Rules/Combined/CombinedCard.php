<?php

namespace App\Domain\Rules\Combined;

/**
 * Víc dohod z jedné věty složených nad dohodami, které platí teď ({@see CombinedAgreements}).
 *
 * @phpstan-type Note array{text: string, with: list<int>, without: list<int>}
 */
final readonly class CombinedCard
{
    /**
     * @param  list<CombinedPart>  $parts
     * @param  list<Note>  $notes  upozornění, které platí, když řemeslník vybere všechny části `with` a žádnou z `without`
     */
    public function __construct(public array $parts, public array $notes) {}

    /** @return list<int> pořadí částí, které ještě neplatí a řemeslník je vybírá */
    public function optional(): array
    {
        return array_keys(array_filter($this->parts, fn (CombinedPart $part): bool => ! $part->holds));
    }

    /**
     * Otisk dohod, na kterých karta stojí: co části nahradí, ukončí, co už platí a na co karta upozorňuje. Jméno rozsahu
     * ani oslovení v něm není, na zápisu nic nemění.
     */
    public function basis(): string
    {
        return hash('sha256', json_encode([
            array_map(fn (CombinedPart $part): array => [$part->rule->supersedes, $part->rule->ends, $part->holds, $part->basis, $part->crosses], $this->parts),
            $this->notes,
        ], JSON_THROW_ON_ERROR));
    }
}
