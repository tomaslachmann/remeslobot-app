<?php

namespace App\Domain\Jobs;

use App\Domain\Actions\Rejection;

/**
 * Místo realizace (CONTEXT: Místo realizace): adresa, kde se zakázka provádí. Zatím jen text;
 * strukturovanou adresu s polohou a dojezdy přidá #143, proto se drží jako hodnotový objekt
 * a akce s ní pracují jako s celkem.
 *
 * Vzniká u volajícího jako vstup akce, proto se ověřuje až v akci ({@see self::validated()}):
 * prázdná adresa je odmítnutí `invalid_job_site` přes `Actions::run`, ne výjimka mimo něj.
 */
final readonly class JobSite
{
    public function __construct(public string $address) {}

    /**
     * Prázdný nebo chybějící text znamená „zatím neznámé místo“.
     */
    public static function fromText(?string $text): ?self
    {
        $text = trim((string) $text);

        return $text === '' ? null : new self($text);
    }

    /** @throws Rejection */
    public function validated(): self
    {
        return trim($this->address) !== '' ? $this : throw new Rejection('invalid_job_site', 'Místo realizace musí mít adresu.');
    }
}
