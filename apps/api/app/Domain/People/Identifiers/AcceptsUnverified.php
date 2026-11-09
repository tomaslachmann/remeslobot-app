<?php

namespace App\Domain\People\Identifiers;

/**
 * Schopnost druhu identifikátoru odmítnout hodnotu, kterou o sobě uvedl sám zákazník a nikdo ji
 * neověřil (#804). Platnost identifikátoru tím nemění: je to jen brána k neověřenému kontaktu.
 */
interface AcceptsUnverified
{
    /** @param  string  $normalized  hodnota z {@see IdentifierType::normalize()} */
    public function acceptsUnverified(string $normalized): bool;
}
