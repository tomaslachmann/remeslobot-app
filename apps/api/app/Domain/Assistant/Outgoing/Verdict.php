<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\ClaimChecks\CheckVerdict;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Verdikt nad odchozím textem ({@see OutgoingText::judge()}): prošel ({@see $draft}), nebo výsledek pro model
 * ({@see $outcome}: další pokus, vyčerpané pokusy, nebo odmítnutí cesty, které se nepočítá). Když pokusy došly
 * na nálezu a kanál má zálohu, nese ji {@see $fallback}. Další pokus, který vrací jen jmenovaná tvrzení
 * ({@see Malformed::$namedOnly}), nese {@see $namedOnly}. Text, který prošel, nese odpovědi kontroly na otázky kanálu
 * ({@see AsksCheck}); `null` = kontrola neběžela, takže je nikdo neposoudil. K záloze po nálezu kontroly patří i to, co
 * kontrola našla ({@see $found}): kanál, jehož záloha je totéž znění ke schválení, podle toho řekne, proč čeká.
 */
final readonly class Verdict
{
    /** @param  array<string, bool>|null  $answers */
    private function __construct(public ?Draft $draft, public ?ToolOutcome $outcome, public ?string $fallback = null, public bool $namedOnly = false, public ?array $answers = null, public ?CheckVerdict $found = null) {}

    /** @param  array<string, bool>|null  $answers */
    public static function pass(Draft $draft, ?array $answers = null): self
    {
        return new self($draft, null, answers: $answers);
    }

    public static function fail(ToolOutcome $outcome, bool $namedOnly = false): self
    {
        return new self(null, $outcome, namedOnly: $namedOnly);
    }

    public static function spent(ToolOutcome $outcome, ?string $fallback, ?CheckVerdict $found = null): self
    {
        return new self(null, $outcome, $fallback, found: $fallback === null ? null : $found);
    }

    /** Výsledek pro model; jen u textu, který neprošel. */
    public function outcome(): ToolOutcome
    {
        return $this->outcome ?? throw new \LogicException('Text prošel, výsledek neúspěchu nemá.');
    }
}
