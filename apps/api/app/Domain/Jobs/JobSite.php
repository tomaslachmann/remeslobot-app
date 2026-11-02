<?php

namespace App\Domain\Jobs;

use InvalidArgumentException;

/**
 * Místo realizace (CONTEXT: Místo realizace): adresa, kde se zakázka provádí. Zatím jen text;
 * strukturovanou adresu s polohou a dojezdy přidá #143, proto se drží jako hodnotový objekt
 * a akce s ní pracují jako s celkem.
 */
final readonly class JobSite
{
    public function __construct(public string $address)
    {
        if (trim($address) === '') {
            throw new InvalidArgumentException('Místo realizace musí mít adresu.');
        }
    }

    /**
     * Prázdný nebo chybějící text znamená „zatím neznámé místo“.
     */
    public static function fromText(?string $text): ?self
    {
        $text = trim((string) $text);

        return $text === '' ? null : new self($text);
    }
}
