<?php

namespace App\Domain\Sms\Usage;

/**
 * Co o odeslané SMS řekl poskytovatel v doručence (#1035): počet částí a cena s měnou. Co doručenka nenese, je `null`.
 * Cena je v miliontinách měny (0,0589 EUR = 58900), cena a měna jsou vždy spolu.
 */
final readonly class ProviderUsage
{
    public function __construct(
        public ?int $parts = null,
        public ?int $priceMicro = null,
        public ?string $currency = null,
    ) {}

    /** Cena z desetinného čísla jako text („0.0589“) na miliontiny; `null` u čehokoli jiného než nezáporné číslo. */
    public static function priceMicro(string $price): ?int
    {
        [$whole, $fraction] = [...explode('.', $price, 2), ''];
        $digits = substr($fraction, 0, 6);
        if ($whole === '' || ! ctype_digit($whole) || ($fraction !== '' && ! ctype_digit($fraction))) {
            return null;
        }

        return (int) $whole * 1_000_000 + (int) str_pad($digits, 6, '0');
    }
}
