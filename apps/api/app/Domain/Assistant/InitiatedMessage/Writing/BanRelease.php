<?php

namespace App\Domain\Assistant\InitiatedMessage\Writing;

/**
 * Zákaz z dohody řemeslníka, který vlastní text drží a který smí řemeslník pro tuhle jednu zprávu pustit
 * ({@see CustomerWriting::release()}; ADR 0051, scénář 24).
 */
final readonly class BanRelease
{
    public function __construct(
        /** Kanonická věta dohody, která zprávu drží. */
        public string $sentence,
        /** Text pro model, když zprávu řemeslník nechtěl: zákaz platí a nic neodešlo. */
        public string $refusal,
        /** Zakázka zprávy, když dohoda platí právě pro ni: karta ji pak jmenuje, ať je vidět, které věci se zákaz týká. */
        public ?string $jobId = null,
    ) {}
}
