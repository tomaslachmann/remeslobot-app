<?php

namespace Tests\Support\Sms;

use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Podepsané webhooky Vonage v testech (#1033, #241): JWT HS256 tajemstvím vygenerovaným v testu, `iat` podle hodin aplikace,
 * `payload_hash` = SHA-256 syrového těla. Skutečné tajemství ani Vonage se nepoužívá.
 */
final class VonageWebhooks
{
    public const string INBOUND_URI = '/api/webhooks/vonage/messages/inbound';

    public const string STATUS_URI = '/api/webhooks/vonage/messages/status';

    /** @param  array<string, mixed>  $claims  přepíše nebo (s `null`) vynechá claim platného tokenu */
    public static function token(string $secret, string $body, array $claims = [], string $algorithm = 'HS256'): string
    {
        $payload = array_filter([
            'iat' => CarbonImmutable::now()->getTimestamp(),
            'jti' => (string) Str::uuid(),
            'iss' => 'Vonage',
            'payload_hash' => hash('sha256', $body),
            'api_key' => 'abcd1234',
            'application_id' => (string) Str::uuid(),
            ...$claims,
        ], fn (mixed $value) => $value !== null);

        return JWT::encode($payload, $secret, $algorithm);
    }

    /** Vygeneruje tajemství podpisu a nastaví ho aplikaci. */
    public static function configureSecret(): string
    {
        $secret = bin2hex(random_bytes(32));
        config(['vonage.signature_secret' => $secret]);

        return $secret;
    }

    /**
     * Tělo příchozí SMS, jak ho posílá Messages API (pole ověřená v #17); čísla jsou číslice bez `+`.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function inboundSms(string $from, string $to, string $text, string $uuid, array $overrides = []): string
    {
        return json_encode([
            'channel' => 'sms',
            'message_uuid' => $uuid,
            'to' => $to,
            'from' => $from,
            'timestamp' => '2026-12-03T10:00:00Z',
            'text' => $text,
            'sms' => ['num_messages' => '1'],
            'usage' => ['currency' => 'EUR', 'price' => '0.0057'],
            ...$overrides,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Tělo stavu odeslané SMS (Message Status), jak ho popisuje dokumentace Messages API: `from` je naše číslo,
     * `client_ref` reference pokusu; `rejected` a `undeliverable` nesou objekt `error` s číselným kódem v `title`.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function status(string $status, string $from, ?string $clientRef, string $uuid, array $overrides = []): string
    {
        $failed = in_array($status, ['rejected', 'undeliverable'], true);

        return json_encode(array_filter([
            'message_uuid' => $uuid,
            'to' => '420731000111',
            'from' => $from,
            'timestamp' => '2026-12-04T10:00:02Z',
            'status' => $status,
            'channel' => 'sms',
            'client_ref' => $clientRef,
            'error' => $failed ? [
                'type' => 'https://developer.vonage.com/api-errors/messages#1320',
                'title' => '1320',
                'detail' => 'Message failed because the number 420731000111 is invalid.',
                'instance' => 'bf0ca0bf927b3b52e3cb03217e1a1ddf',
            ] : null,
            'usage' => ['currency' => 'EUR', 'price' => '0.0057'],
            'destination' => ['network_code' => '23003'],
            'sms' => ['count_total' => '1'],
            ...$overrides,
        ], fn (mixed $value) => $value !== null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** Pošle syrové tělo na `$uri`; s `$secret` podepsané, s `null` bez hlavičky `Authorization`. */
    public static function post(TestCase $test, string $body, ?string $secret, string $uri = self::INBOUND_URI): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($secret !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.self::token($secret, $body);
        }

        return $test->call('POST', $uri, [], [], [], $server, $body);
    }
}
