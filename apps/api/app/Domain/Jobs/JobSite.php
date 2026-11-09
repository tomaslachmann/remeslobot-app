<?php

namespace App\Domain\Jobs;

use App\Domain\Actions\Rejection;
use App\Domain\Jobs\Actions\SetJobSite;

/**
 * Místo realizace (CONTEXT: Místo realizace): adresa, kde se zakázka provádí. `address` je vždy
 * text, jak ho řekl zákazník nebo zapsal řemeslník, nikdy text od poskytovatele geocodingu (#818).
 * Ověřené je místo, které má `placeId` poskytovatele; souřadnice nenese, polohu dá
 * `Geocoding::location()` (podmínky Google, rozbor v #816).
 *
 * Při založení zakázky vzniká u volajícího jako vstup akce, proto se ověřuje až v akci
 * ({@see self::forNewJob()}): prázdná adresa je odmítnutí `invalid_job_site` přes `Actions::run`,
 * ne výjimka mimo něj. Ověřené místo vzniká jen akcí {@see SetJobSite}.
 */
final readonly class JobSite
{
    public function __construct(
        public string $address,
        public ?string $placeId = null,
    ) {}

    /**
     * Prázdný nebo chybějící text znamená „zatím neznámé místo“.
     */
    public static function fromText(?string $text): ?self
    {
        $text = trim((string) $text);

        return $text === '' ? null : new self($text);
    }

    public function verified(): bool
    {
        return $this->placeId !== null;
    }

    /**
     * Místo jako vstup založení zakázky: jen text. `placeId` tudy nejde, musel by být mezi
     * nabídnutými k adrese zakázky, a ta ještě není.
     *
     * @throws Rejection
     */
    public function forNewJob(): self
    {
        if (trim($this->address) === '') {
            throw new Rejection('invalid_job_site', 'Místo realizace musí mít adresu.');
        }
        if ($this->placeId !== null) {
            throw new Rejection('invalid_job_site', 'Ověřené místo realizace vzniká až u založené zakázky.');
        }

        return $this;
    }
}
