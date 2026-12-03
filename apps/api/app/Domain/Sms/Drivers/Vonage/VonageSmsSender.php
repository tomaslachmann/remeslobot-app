<?php

namespace App\Domain\Sms\Drivers\Vonage;

use App\Domain\Company\Numbers\Configured\ConfiguredAssistantNumbers;
use App\Domain\Sms\Drivers\SmsDriver;
use App\Domain\Sms\SmsMessage;
use App\Domain\Sms\SmsResult;
use App\Support\Logging\ThrottledAlert;
use DomainException;
use Firebase\JWT\JWT;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Ovladač SMS přes Vonage Messages API (#243, ověřeno v #17 11. 11. 2026): `POST {vonage.api_url}/v1/messages`
 * s `channel=sms`, autorizace JWT aplikace (RS256, soukromý klíč z `vonage.private_key`, krátká platnost).
 * Čísla jdou jako číslice E.164 bez `+`, textový odesílatel beze změny; `client_ref` je reference pokusu.
 *
 * Výsledek: 2xx s `message_uuid` je přijato; timeout, výpadek spojení, 429 a 5xx se neví (nikdy nové odeslání);
 * ostatní 4xx je odmítnuto s kódem důvodu podle stavu HTTP. Do logu jde jen stav, `type` chyby a reference
 * pokusu: číslo příjemce, text ani klíč ne.
 */
final readonly class VonageSmsSender implements SmsDriver
{
    /** Platnost JWT aplikace v sekundách (Vonage: nejméně 30 s, nejvýš 24 h). */
    private const int TOKEN_SECONDS = 60;

    private const int ALERT_SECONDS = 3600;

    /** Kód důvodu odmítnutí podle stavu HTTP; jiný stav 4xx je {@see self::REJECTED}. */
    private const array REASONS = [
        400 => 'provider_bad_request',
        401 => 'provider_unauthorized',
        402 => 'provider_payment_required',
        403 => 'provider_forbidden',
        404 => 'provider_not_found',
        422 => 'provider_invalid_message',
    ];

    private const string REJECTED = 'provider_rejected';

    /** Chybí nebo je neplatné ID aplikace či klíč: nic se neodeslalo. */
    public const string NOT_CONFIGURED = 'provider_not_configured';

    public function name(): string
    {
        return 'vonage';
    }

    /** Čísla parťáka nakoupená u Vonage (do zprovoznění funkcionality z konfigurace, TODO(#17)). */
    public function assistantNumbers(): string
    {
        return ConfiguredAssistantNumbers::class;
    }

    public function send(SmsMessage $message): SmsResult
    {
        $token = $this->token();
        if ($token === null) {
            return SmsResult::rejected(self::NOT_CONFIGURED);
        }
        try {
            $response = Http::baseUrl(Config::string('vonage.api_url'))
                ->acceptJson()
                ->asJson()
                ->withToken($token)
                ->connectTimeout(Config::integer('sms.vonage.connect_timeout'))
                ->timeout(Config::integer('sms.vonage.timeout'))
                ->post('/v1/messages', self::body($message));
        } catch (ConnectionException|TransferException $e) {
            Log::warning('Vonage neodpověděl, výsledek odeslání SMS se neví.', ['exception' => $e::class, 'reference' => $message->reference]);

            return SmsResult::unknown();
        }

        return $this->result($response, $message);
    }

    /** Doručuje, jen když má ID aplikace a platný klíč. */
    public function delivers(): bool
    {
        return $this->token() !== null;
    }

    private function result(Response $response, SmsMessage $message): SmsResult
    {
        $status = $response->status();
        $uuid = $response->json('message_uuid');
        if ($response->successful() && is_string($uuid) && $uuid !== '') {
            return SmsResult::accepted($this->name(), $uuid);
        }
        $type = $response->json('type');
        $context = ['status' => $status, 'type' => is_string($type) ? $type : null, 'reference' => $message->reference];
        if (! $response->clientError() || $status === 429) {
            Log::warning('Vonage odpověděl bez výsledku, výsledek odeslání SMS se neví.', $context);

            return SmsResult::unknown();
        }
        $reason = self::REASONS[$status] ?? self::REJECTED;
        Log::warning('Vonage odmítl SMS.', [...$context, 'reason' => $reason]);

        return SmsResult::rejected($reason);
    }

    /** @return array<string, string> */
    private static function body(SmsMessage $message): array
    {
        return [
            'message_type' => 'text',
            'channel' => 'sms',
            'to' => ltrim($message->to, '+'),
            'from' => ltrim($message->from, '+'),
            'text' => $message->text,
            ...($message->reference === null ? [] : ['client_ref' => $message->reference]),
        ];
    }

    /** JWT aplikace, nebo `null` při chybě konfigurace (nahlášené bez hodnot). */
    private function token(): ?string
    {
        $applicationId = config('vonage.application_id');
        $encoded = config('vonage.private_key');
        if (! is_string($applicationId) || $applicationId === '' || ! is_string($encoded) || $encoded === '') {
            return self::misconfigured('VONAGE_APPLICATION_ID nebo VONAGE_PRIVATE_KEY_BASE64 chybí: SMS přes Vonage neodejdou.');
        }
        $pem = base64_decode($encoded, true);
        $key = $pem === false ? false : openssl_pkey_get_private($pem);
        if ($key === false) {
            return self::misconfigured('VONAGE_PRIVATE_KEY_BASE64 není soukromý klíč PEM v base64: SMS přes Vonage neodejdou.');
        }
        $now = now()->getTimestamp();
        try {
            return JWT::encode([
                'application_id' => $applicationId,
                'iat' => $now,
                'exp' => $now + self::TOKEN_SECONDS,
                'jti' => (string) Str::uuid7(),
            ], $key, 'RS256');
        } catch (DomainException|InvalidArgumentException|UnexpectedValueException $e) {
            return self::misconfigured('Klíč VONAGE_PRIVATE_KEY_BASE64 odmítla knihovna JWT ('.$e::class.'): SMS přes Vonage neodejdou.');
        }
    }

    /** Chyba konfigurace do logu bez hodnot, nejvýš jednou za hodinu ({@see ThrottledAlert}). */
    private static function misconfigured(string $message): null
    {
        ThrottledAlert::critical('vonage-sms-config-alert', self::ALERT_SECONDS, $message);

        return null;
    }
}
