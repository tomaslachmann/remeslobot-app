<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Verdikt nad odchozím textem ({@see OutgoingText::judge()}): prošel ({@see $draft}), nebo výsledek pro model
 * ({@see $outcome}: další pokus, vyčerpané pokusy, nebo odmítnutí cesty, které se nepočítá). Když pokusy došly
 * na nálezu a kanál má zálohu, nese ji {@see $fallback}.
 */
final readonly class Verdict
{
    private function __construct(public ?Draft $draft, public ?ToolOutcome $outcome, public ?string $fallback = null) {}

    public static function pass(Draft $draft): self
    {
        return new self($draft, null);
    }

    public static function fail(ToolOutcome $outcome): self
    {
        return new self(null, $outcome);
    }

    public static function spent(ToolOutcome $outcome, ?string $fallback): self
    {
        return new self(null, $outcome, $fallback);
    }

    /** Výsledek pro model; jen u textu, který neprošel. */
    public function outcome(): ToolOutcome
    {
        return $this->outcome ?? throw new \LogicException('Text prošel, výsledek neúspěchu nemá.');
    }
}
