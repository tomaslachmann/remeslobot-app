<?php

namespace App\Domain\Proposals\Allowances;

use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Reason;

/**
 * Jak o úkonech karty rozhodují dohody teď (#2537): pustily by je bez ptaní, a když ne, ptá se Bára kvůli střetu dvou
 * dohod ({@see Decision::crossing()})? Větu o střetu skládá jen tohle místo a jen z rozhodnutí; o druhu dohody ani
 * o tom, čeho se karta týká, neví nic. Čte ve firmě z kontextu volajícího.
 */
final readonly class CardStanding
{
    /** Zakladatel 29. 12. 2026. Věty dohod končí tečkou, za poslední uvozovkou proto už není. */
    private const string CROSSING = 'Ptám se, protože se tu kříží dvě naše dohody: „%s“ a „%s“';

    private function __construct(
        public bool $allowed,
        /** Věta o střetu, kvůli kterému se Bára ptá; `null`, když žádný není. */
        public ?string $because = null,
        /** Oblast úkonu, u kterého se dohody střetly; `null` bez střetu a u úkonu bez oblasti. */
        public ?string $area = null,
        /** Verze dohody, která úkon ve střetu drží; `null` bez střetu. */
        public ?string $heldBy = null,
    ) {}

    /** @param  list<Act>  $acts */
    public static function of(array $acts): self
    {
        $allowed = true;
        foreach ($acts as $act) {
            $decision = app(Authorization::class)->decide($act);
            $crossing = $decision->crossing();
            if ($crossing !== null) {
                return new self(false, sprintf(self::CROSSING, $crossing[0]->rule->sentence, $crossing[1]->rule->sentence), $act->area,
                    array_find($crossing, fn (Reason $reason): bool => $reason->says?->stricterThan(Execution::Allow) === true)?->rule->versionId);
            }
            $allowed = $allowed && $decision->allowed();
        }

        return new self($allowed);
    }
}
