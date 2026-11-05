<?php

namespace App\Domain\Crystallization\Delta;

/**
 * Oprava z okna, která jmenuje víc slotů (návrh §3.4): oprava mění právě jeden slot, takže ji
 * stabilizátor nedostane a po domluvení se z ní stane otázka, kterého slotu se týká. Nese, co
 * model doložil: jmenované sloty, segment přepisu a rozsah znaků v něm (`from` včetně, `to` bez).
 */
final readonly class AmbiguousCorrection
{
    /** @param  non-empty-list<string>  $slots  jmenované sloty, každý jednou */
    public function __construct(
        public array $slots,
        public string $segmentId,
        public int $from,
        public int $to,
    ) {}
}
