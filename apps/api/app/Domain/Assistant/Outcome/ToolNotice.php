<?php

namespace App\Domain\Assistant\Outcome;

/**
 * Vlastní shrnutí nástroje pro „proveď a oznam“. U zprávy zákazníkovi čeká na úspěch
 * předání režimem. U domluveného termínu může nést zakázku pro kartu poptávky.
 */
final readonly class ToolNotice
{
    public function __construct(
        /** `null`: oznámení řídí nástroj sám ({@see self::byAgreement()}). */
        public ?string $text,
        public ?string $jobId = null,
        public bool $afterHandOver = false,
        /**
         * Výsledek pro model, když je oznámení podle dohody o komunikaci jen v deníku (#2537): nástroj, jehož výsledek říká,
         * že řemeslník dostal zprávu, tu dá znění bez ní. `null`: výsledek o oznámení nemluví.
         */
        public ?string $unannounced = null,
    ) {}

    /**
     * Oznámení po předání řídí nástroj sám podle dohody: nese ho v `ToolOutcome::$pendingNotice`, nebo žádné, když dohoda
     * říká „sama“. Rozhodnutí „proveď a oznam“ k němu vlastní nepřidá (#56).
     */
    public static function byAgreement(): self
    {
        return new self(null, afterHandOver: true);
    }
}
