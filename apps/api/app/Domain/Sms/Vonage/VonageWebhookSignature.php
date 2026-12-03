<?php

namespace App\Domain\Sms\Vonage;

use Carbon\CarbonImmutable;
use DomainException;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use Illuminate\Support\Facades\Log;
use stdClass;
use TypeError;
use UnexpectedValueException;
use ValueError;

/**
 * Podepsaný webhook Vonage Messages API (dokumentace Vonage „Signed webhooks“, #1033): JWT
 * z hlavičky `Authorization` podepsaný HS256 tajemstvím podpisu účtu, claim `payload_hash`
 * je SHA-256 těla požadavku a `iat` je v okně níže. Bez tajemství neprojde nic.
 * Odmítnutí jde do logu jen kódem důvodu ({@see SignatureRejection}), ven je obecné 401.
 *
 * Opakované přehrání téhož webhooku v okně (`jti` se nekontroluje) zastaví až příjemce: příchozí SMS
 * unikát (`provider`, `provider_message_id`) v `Inbox` (#241).
 * TODO(#1034): doručenky idempotentní a monotónní (starší stav nepřepíše novější).
 */
final class VonageWebhookSignature
{
    /** Nejvýš tak starý `iat` projde (stejné okno jako #1008). */
    public const int MAX_AGE_SECONDS = 300;

    /** Nejvýš o tolik může být `iat` v budoucnu (rozjeté hodiny Vonage a serveru). */
    public const int MAX_FUTURE_SECONDS = 30;

    public function valid(?string $token, string $body): bool
    {
        $rejection = $this->rejection($token, $body);
        if ($rejection !== null) {
            Log::warning('Webhook Vonage odmítnut.', ['reason' => $rejection->value]);
        }

        return $rejection === null;
    }

    /** Důvod odmítnutí, nebo `null`, když podpis platí. */
    public function rejection(?string $token, string $body): ?SignatureRejection
    {
        $key = VonageSignatureSecret::key();
        if ($key === null) {
            return SignatureRejection::NotConfigured;
        }
        if ($token === null || $token === '') {
            return SignatureRejection::MissingToken;
        }
        $claims = self::claims($token, $key);

        return $claims instanceof SignatureRejection ? $claims : self::claimsRejection($claims, $body);
    }

    /**
     * Ověřené claimy tokenu. Knihovna ověří podpis v konstantním čase a vynutí HS256 (žádné
     * `none` ani jiný algoritmus). `iat` z budoucnosti odmítá bez tolerance; payload v té výjimce
     * vzniká až po ověření podpisu, okno pak uplatní {@see claimsRejection()}.
     * Chytají se jen výjimky neplatného tokenu z knihovny; chyba ve vlastním kódu projde ven.
     */
    private static function claims(string $token, Key $key): stdClass|SignatureRejection
    {
        try {
            return JWT::decode($token, $key);
        } catch (SignatureInvalidException) {
            return SignatureRejection::BadSignature;
        } catch (BeforeValidException $early) {
            $claims = $early->getPayload();

            // `nbf` ani `exp` Vonage neposílá; token s nimi by obešel jejich kontrolu v knihovně.
            return $claims instanceof stdClass && ! isset($claims->nbf) && ! isset($claims->exp) ? $claims : SignatureRejection::FutureIat;
            // `TypeError` a `ValueError` hází knihovna před ověřením podpisu u hlavičky s polem
            // místo řetězce (`kid`, `alg`), i když je nedeklaruje (proto ignore pro PHPStan);
            // try obaluje jen `JWT::decode`, vlastní kód nechytá.
            // @phpstan-ignore catch.neverThrown, catch.neverThrown
        } catch (UnexpectedValueException|DomainException|TypeError|ValueError) {
            return SignatureRejection::MalformedToken;
        }
    }

    private static function claimsRejection(stdClass $claims, string $body): ?SignatureRejection
    {
        $issuedAt = $claims->iat ?? null;
        if (! is_numeric($issuedAt)) {
            return SignatureRejection::MissingIat;
        }
        $age = CarbonImmutable::now()->getTimestamp() - (int) floor((float) $issuedAt);
        if ($age > self::MAX_AGE_SECONDS) {
            return SignatureRejection::StaleIat;
        }
        if (-$age > self::MAX_FUTURE_SECONDS) {
            return SignatureRejection::FutureIat;
        }
        $payloadHash = $claims->payload_hash ?? null;
        if (! is_string($payloadHash) || strlen($payloadHash) !== 64 || ! ctype_xdigit($payloadHash)) {
            return SignatureRejection::PayloadHashInvalid;
        }

        return hash_equals(hash('sha256', $body), strtolower($payloadHash)) ? null : SignatureRejection::PayloadHashMismatch;
    }
}
