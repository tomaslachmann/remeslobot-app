<?php

namespace App\Domain\Ai\Internal\Provider;

/**
 * Request ve tvaru API poskytovatele, jak ho složil překladač: cesta vůči adrese transportu,
 * hlavičky formátu (ne autentizace) a tělo jako JSON.
 */
final readonly class ProviderRequest
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $path,
        public array $headers,
        public string $body,
    ) {}
}
