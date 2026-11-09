<?php

namespace App\Domain\Proposals\Commands;

/**
 * Slova, kterými Bára řekne vlastníkovi rozhovoru, čeho se rozhodnutí kolegy týkalo (#777). Tvary
 * se shodují s věcí, ne s tím, kdo rozhodl, takže věta sedí kolegovi i kolegyni: „Odpověď pro
 * Novákovou má Petr schválenou.“ Je v nich jen to, co příkaz ví jistě, žádný text karty.
 */
final readonly class DecisionWords
{
    public function __construct(
        public string $thing,
        public string $approved,
        public string $declined,
        public string $withdrawn,
        public string $failed,
    ) {}

    // TODO(#780): nový příkaz s kartou v rozhovoru implementuje DescribesDecision.
    /** Příkaz bez vlastních slov. */
    public static function general(): self
    {
        return new self('To', 'schválené', 'zamítnuté', 'zrušené', 'nepovedlo se to');
    }
}
