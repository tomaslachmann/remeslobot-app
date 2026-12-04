<?php

namespace App\Domain\Sms\Drivers\Vonage\Usage;

use App\Domain\Sms\Drivers\Vonage\Status\VonageStatusReceipts;
use App\Domain\Sms\Usage\ProviderUsage;
use App\Domain\Sms\Usage\SmsUsages;

/**
 * Počet částí a cena z doručenky Vonage Messages API (stavový webhook `channel=sms`, dokumentace
 * https://developer.vonage.com/en/api/messages): `sms.count_total` je počet SMS, do kterých se zpráva rozdělila,
 * `usage.price` a `usage.currency` (ISO 4217) cena jako text. Které stavy `usage` nesou, dokumentace neříká,
 * proto se bere z každé doručenky, která ho má. Zapisuje ho {@see SmsUsages::recordReceipt()}
 * z obsluhy status webhooku ({@see VonageStatusReceipts}). Co chybí nebo nedává smysl, je `null`.
 */
final class VonageReceiptUsage
{
    /** @param  array<mixed>  $payload  tělo doručenky */
    public static function fromPayload(array $payload): ProviderUsage
    {
        $parts = self::field($payload, 'sms', 'count_total');
        $price = self::field($payload, 'usage', 'price');
        $currency = self::field($payload, 'usage', 'currency');
        $priceMicro = is_string($price) ? ProviderUsage::priceMicro($price) : null;
        $priced = $priceMicro !== null && is_string($currency) && strlen($currency) === 3 && ctype_alpha($currency);

        return new ProviderUsage(
            parts: self::parts($parts),
            priceMicro: $priced ? $priceMicro : null,
            currency: $priced ? strtoupper((string) $currency) : null,
        );
    }

    /** Nejvyšší počet částí, který poskytovatel složí (zřetězená SMS má nejvýš 255 částí); víc je chyba doručenky. */
    private const int MAX_PARTS = 255;

    private static function parts(mixed $value): ?int
    {
        $text = is_string($value) || is_int($value) ? (string) $value : '';

        return $text !== '' && strlen($text) <= 3 && ctype_digit($text) && (int) $text >= 1 && (int) $text <= self::MAX_PARTS ? (int) $text : null;
    }

    /** @param  array<mixed>  $payload */
    private static function field(array $payload, string $group, string $name): mixed
    {
        $values = $payload[$group] ?? null;

        return is_array($values) ? ($values[$name] ?? null) : null;
    }
}
