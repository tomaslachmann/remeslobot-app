<?php

namespace App\Domain\Sms\Vonage;

use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Tajemství podpisu webhooků Vonage z konfigurace (`vonage.signature_secret`) jako klíč HS256.
 * Chybějící nebo krátké tajemství je chyba konfigurace, ne útok: nahlásí se do logu bez hodnoty,
 * nejvýš jednou za hodinu (vzor `SmsDailyCap::alert`), ať útok s neplatnými tokeny log nezahltí.
 */
final class VonageSignatureSecret
{
    /** `firebase/php-jwt` u HS256 odmítne klíč kratší než 256 bitů. */
    public const int MIN_BYTES = 32;

    private const int ALERT_SECONDS = 3600;

    /** Klíč pro ověření, nebo `null` při chybě konfigurace (už nahlášené). */
    public static function key(): ?Key
    {
        $secret = config('vonage.signature_secret');
        if (! is_string($secret) || $secret === '') {
            return self::misconfigured('VONAGE_SIGNATURE_SECRET chybí: webhooky Vonage nic nepřijmou.');
        }
        if (strlen($secret) < self::MIN_BYTES) {
            return self::misconfigured('VONAGE_SIGNATURE_SECRET je kratší než '.self::MIN_BYTES.' bajtů: knihovna JWT ho pro HS256 odmítne a webhooky Vonage nic nepřijmou.');
        }
        try {
            return new Key($secret, 'HS256');
        } catch (InvalidArgumentException $e) {
            return self::misconfigured('VONAGE_SIGNATURE_SECRET odmítla knihovna JWT ('.$e::class.'): webhooky Vonage nic nepřijmou.');
        }
    }

    private static function misconfigured(string $message): null
    {
        if (Cache::add('vonage-signature-secret-alert', true, self::ALERT_SECONDS)) {
            Log::critical($message);
        }

        return null;
    }
}
