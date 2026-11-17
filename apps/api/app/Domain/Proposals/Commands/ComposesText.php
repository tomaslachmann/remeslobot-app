<?php

namespace App\Domain\Proposals\Commands;

/**
 * Odložený příkaz, který text karty schválení skládá sám ze svého vstupu (review PR #520): karta
 * pak nemůže říkat jinou částku nebo věc, než jaká se po souhlasu provede. Schválení s takovým
 * příkazem chybějící text doplní a jiný než tenhle odmítne (`Types\Approval\ComposedText`).
 */
interface ComposesText extends DeferredCommand
{
    /**
     * Text karty ze vstupu, ve firmě z kontextu; `null`, když z něj text složit nejde (položka
     * neexistuje). Takový vstup pak odmítne {@see DeferredCommand::validate()}.
     *
     * @param  array<string, mixed>  $input
     */
    public function text(array $input): ?string;
}
