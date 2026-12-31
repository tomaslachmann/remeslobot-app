<?php

namespace App\Domain\Rules\Kinds;

/**
 * Druh, jehož dohoda může být platná, a přitom teď nic nezmění, protože řemeslník domluvil i něco jiného: karta návrhu to
 * řekne, ať nečeká, co nenastane (ADR 0051, scénář 36).
 */
interface NotesOnCard extends RuleKind
{
    /**
     * Věta pro řemeslníka za návrh dohody s parametry `$params`, nebo `null`. Ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $params
     */
    public function cardNote(array $params): ?string;
}
