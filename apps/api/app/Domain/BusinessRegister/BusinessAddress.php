<?php

namespace App\Domain\BusinessRegister;

/**
 * Adresa sídla po částech, jak je potřebuje doklad: ulice (u obce bez ulic část obce), číslo
 * domu („1522/53a“), obec (v Praze městský obvod, „Praha 7“), PSČ a stát (ISO 3166-1 alpha-2).
 */
final readonly class BusinessAddress
{
    /** Tvar státu (ISO 3166-1 alpha-2); pravidlo `regex` požadavku na údaje firmy ho používá taky. */
    public const string COUNTRY_PATTERN = '/^[A-Z]{2}$/';

    public function __construct(
        public ?string $street,
        public ?string $buildingNumber,
        public ?string $city,
        public ?string $postalCode,
        public ?string $country,
    ) {}
}
