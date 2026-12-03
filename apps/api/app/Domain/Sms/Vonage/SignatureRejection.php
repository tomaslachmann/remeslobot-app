<?php

namespace App\Domain\Sms\Vonage;

/**
 * Kód důvodu, proč webhook Vonage neprošel ověřením podpisu (#1033). Jde jen do logu, ven je
 * vždy obecné 401; z tokenu ani těla se do logu nic nedostane.
 */
enum SignatureRejection: string
{
    /** Chyba konfigurace: tajemství podpisu chybí, je krátké nebo ho knihovna odmítla. */
    case NotConfigured = 'not_configured';
    case MissingToken = 'missing_token';
    case MalformedToken = 'malformed_token';
    case BadSignature = 'bad_signature';
    case MissingIat = 'missing_iat';
    case StaleIat = 'stale_iat';
    case FutureIat = 'future_iat';
    case PayloadHashInvalid = 'payload_hash_invalid';
    case PayloadHashMismatch = 'payload_hash_mismatch';
}
