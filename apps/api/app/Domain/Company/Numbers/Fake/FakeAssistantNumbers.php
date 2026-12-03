<?php

namespace App\Domain\Company\Numbers\Fake;

use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\Company\Numbers\Configured\ConfiguredAssistantNumbers;

/**
 * Čísla parťáka ve světě falešného ovladače SMS (`SMS_DRIVER=fake`, #243): nastavené číslo patří své firmě,
 * každá jiná firma dostane pevné smyšlené {@see self::NUMBER}. SMS místnosti tak lokálně a v testech fungují
 * bez konfigurace Vonage (ukázkové firmy mají náhodné UUID). Falešný ovladač nikam neposílá, takže smyšlené
 * číslo nikdy neodejde ven. Firmu k číslu hledá jen konfigurace: smyšlené číslo nepatří nikomu.
 */
final readonly class FakeAssistantNumbers implements AssistantNumbers
{
    /** Smyšlené číslo parťáka (E.164) pro firmy bez nastaveného čísla. */
    public const string NUMBER = '+420296000999';

    public function __construct(private ConfiguredAssistantNumbers $configured) {}

    public function companyFor(string $number): ?string
    {
        return $this->configured->companyFor($number);
    }

    public function numberOf(string $companyId): string
    {
        return $this->configured->numberOf($companyId) ?? self::NUMBER;
    }
}
